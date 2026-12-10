// AT-7.3: 5,000 students take one online exam at the same time.
// Pass criteria (thresholds below): 0 lost answers, p95 autosave < 150 ms, p95 submit < 1 s.
//
//   node load/k6/seed-exam.mjs ...            (see that file; writes load/k6/seed.json)
//   k6 run -e BASE_URL=https://staging.example.test -e LOAD_STUDENT_PASSWORD=... load/k6/exam-5000.js
//
// Each virtual user is one student on a phone: it signs in, starts the attempt with a device id, and answers every
// question with a short think time, keeping a local journal with increasing sequence numbers like the mobile client.
// Some answers are changed later, and every few saves an older journal entry is replayed (a reconnecting phone) to
// prove the server keeps the newest. After submitting, the student reads the attempt back and every answer the server
// acknowledged must be there with the latest sequence number; anything else counts as a lost answer.
import http from 'k6/http';
import { check, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';
import { SharedArray } from 'k6/data';
import exec from 'k6/execution';

const seed = JSON.parse(open('./seed.json'));
const logins = new SharedArray('logins', () => seed.logins);
const BASE = __ENV.BASE_URL;
const PASSWORD = __ENV.LOAD_STUDENT_PASSWORD;
const VUS = Number(__ENV.VUS || logins.length);
const THINK = Number(__ENV.THINK_SECONDS || 3);

const autosave = new Trend('exam_autosave_ms', true);
const submit = new Trend('exam_submit_ms', true);
const lost = new Counter('exam_lost_answers');
const rejected = new Counter('exam_rejected_saves');

export const options = {
  scenarios: {
    exam: { executor: 'per-vu-iterations', vus: VUS, iterations: 1, maxDuration: '30m', gracefulStop: '2m' },
  },
  thresholds: {
    exam_lost_answers: ['count==0'],
    exam_rejected_saves: ['count==0'],
    exam_autosave_ms: ['p(95)<150'],
    exam_submit_ms: ['p(95)<1000'],
    checks: ['rate>0.99'],
  },
  setupTimeout: '2m',
};

const json = (token, device) => ({
  headers: { 'Content-Type': 'application/json', Authorization: `Bearer ${token}`, ...(device ? { 'X-Device-Id': device } : {}) },
  timeout: '30s',
});

/** A plausible response for any question type; [variant] changes the answer so a later save differs from an earlier one. */
function answer(q, variant) {
  switch (q.type) {
    case 'SINGLE_CHOICE': return { keys: [q.options[variant % q.options.length].key] };
    case 'MULTIPLE_CHOICE': return { keys: q.options.filter((_, i) => (i + variant) % 2 === 0).map((o) => o.key) };
    case 'TRUE_FALSE': return { value: variant % 2 === 0 };
    case 'NUMERIC': return { number: 4 + variant };
    case 'FILL_BLANK': return { blanks: Array.from({ length: q.blanks || 1 }, (_, i) => `إجابة ${i + variant}`) };
    case 'MATCHING': return { pairs: Object.fromEntries(q.options.map((_, i) => [String(i), (i + variant) % q.options.length])) };
    case 'ORDERING': return { order: q.options.map((_, i) => (i + variant) % q.options.length) };
    default: return { text: `إجابة الطالب رقم ${variant} — نوحّد المقامات ثم نجمع البسط` };
  }
}

export default function () {
  const login = logins[(exec.vu.idInTest - 1) % logins.length];
  const device = `k6-${exec.vu.idInTest}`;
  const auth = http.post(`${BASE}/api/v1/auth/token`, JSON.stringify({ grantType: 'password', tenantCode: seed.tenant, login, password: PASSWORD }), { headers: { 'Content-Type': 'application/json' } });
  if (!check(auth, { 'signed in': (r) => r.status === 200 })) return;
  const token = auth.json('accessToken');

  sleep(Math.random() * 20); // students open the exam over ~20 seconds
  const start = http.post(`${BASE}/api/v1/sittings/${seed.sittingId}/attempts`, JSON.stringify({ deviceId: device, clientTime: new Date().toISOString() }), json(token, device));
  if (!check(start, { 'attempt started': (r) => r.status === 201 })) return;
  const paper = start.json();
  const questions = paper.sections.flatMap((s) => s.questions);

  const journal = {}; // examQuestionId → { seq, response }
  let seq = 0;
  const send = (items) => {
    const res = http.post(`${BASE}/api/v1/attempts/${paper.attemptId}/answers`, JSON.stringify(items), json(token, device));
    autosave.add(res.timings.duration);
    if (!check(res, { 'autosave accepted': (r) => r.status === 202 })) { rejected.add(1); return; }
    const ack = res.json('acknowledged');
    for (const it of items) if ((ack[it.examQuestionId] || 0) < journal[it.examQuestionId].seq) lost.add(1); // the newest must be kept
  };

  questions.forEach((q, i) => {
    sleep(THINK * (0.5 + Math.random()));
    seq += 1;
    journal[q.examQuestionId] = { seq, response: answer(q, 0) };
    send([{ examQuestionId: q.examQuestionId, clientSeq: seq, clientSavedAt: new Date().toISOString(), response: journal[q.examQuestionId].response }]);
    if (i % 5 === 4) {
      // A reconnecting phone replays an old entry for an earlier question: it must not overwrite the newer answer.
      const old = questions[i - 2];
      send([{ examQuestionId: old.examQuestionId, clientSeq: journal[old.examQuestionId].seq - 1, clientSavedAt: new Date().toISOString(), response: answer(old, 7) }]);
    }
  });
  // Change a third of the answers before submitting.
  const changes = questions.filter((_, i) => i % 3 === 0).map((q) => {
    seq += 1;
    journal[q.examQuestionId] = { seq, response: answer(q, 1) };
    return { examQuestionId: q.examQuestionId, clientSeq: seq, clientSavedAt: new Date().toISOString(), response: journal[q.examQuestionId].response };
  });
  send(changes.slice(0, Math.ceil(changes.length / 2)));
  // The rest ride on the submit, as the mobile client does with unacknowledged journal entries.
  const sub = http.post(`${BASE}/api/v1/attempts/${paper.attemptId}/submit`, JSON.stringify(changes.slice(Math.ceil(changes.length / 2))), json(token, device));
  submit.add(sub.timings.duration);
  check(sub, { 'submitted': (r) => r.status === 200 && ['SUBMITTED', 'GRADED'].includes(r.json('status')) });

  // Read back: every journal entry must be stored with its latest sequence number.
  const back = http.get(`${BASE}/api/v1/attempts/${paper.attemptId}`, json(token));
  if (!check(back, { 'attempt readable': (r) => r.status === 200 })) { lost.add(questions.length); return; }
  const saved = Object.fromEntries(back.json().sections.flatMap((s) => s.questions).map((q) => [q.examQuestionId, q.savedSeq]));
  for (const [id, entry] of Object.entries(journal)) if (saved[id] !== entry.seq) lost.add(1);
}
