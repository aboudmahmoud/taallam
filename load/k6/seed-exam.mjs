#!/usr/bin/env node
// Seeds a staging tenant for exam-5000.js: N students with password logins spread over the given classes, and an
// online sitting of an approved ONLINE/BOTH exam open for the next two hours. Writes seed.json for k6.
//
//   node load/k6/seed-exam.mjs --base https://staging.example.test --tenant demo --token <owner access token> \
//        --exam <examId> --year <academicYearId> --classes <classId,classId,...> [--students 5000] [--out load/k6/seed.json]
//
// The password is read from LOAD_STUDENT_PASSWORD (never stored in the repository); it must meet the password policy.
// Run it against a staging or local environment only: it creates real records.
import { writeFileSync } from 'node:fs';

const args = Object.fromEntries(process.argv.slice(2).reduce((acc, a, i, all) => (a.startsWith('--') ? [...acc, [a.slice(2), all[i + 1]]] : acc), []));
for (const k of ['base', 'tenant', 'token', 'exam', 'year', 'classes']) if (!args[k]) throw new Error(`--${k} is required`);
const password = process.env.LOAD_STUDENT_PASSWORD;
if (!password) throw new Error('Set LOAD_STUDENT_PASSWORD');
const total = Number(args.students ?? 5000);
const classes = args.classes.split(',');
const out = args.out ?? 'load/k6/seed.json';
const run = Date.now().toString(36);

async function api(method, path, body) {
  for (let attempt = 0; ; attempt++) {
    const res = await fetch(`${args.base}${path}`, {
      method,
      headers: { Authorization: `Bearer ${args.token}`, 'Content-Type': 'application/json', 'Idempotency-Key': crypto.randomUUID() },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (res.status === 429 && attempt < 5) { await new Promise((r) => setTimeout(r, 1000 * (attempt + 1))); continue; }
    const text = await res.text();
    if (!res.ok) throw new Error(`${method} ${path} → ${res.status} ${text}`);
    return text ? JSON.parse(text) : null;
  }
}

const branchId = (await api('GET', '/api/v1/branches'))[0].id;
const studentRole = (await api('GET', '/api/v1/roles')).find((r) => r.key === 'student').id;
const today = new Date().toISOString().slice(0, 10);
const logins = [];
const pool = 16;
let next = 0;
async function worker() {
  while (next < total) {
    const i = next++;
    const s = await api('POST', '/api/v1/students', { branchId, fullName: { ar: `طالب تحميل ${i + 1}` }, birthDate: '2012-01-01', gender: i % 2 ? 'FEMALE' : 'MALE' });
    await api('POST', `/api/v1/students/${s.id}/enrollments`, { academicYearId: args.year, classSectionId: classes[i % classes.length], enrolledOn: today });
    const login = `load-${run}-${i + 1}`;
    await api('POST', '/api/v1/users', {
      displayName: `طالب تحميل ${i + 1}`, loginCode: login, initialPassword: password, personType: 'STUDENT', personId: s.id,
      roles: [{ roleId: studentRole, scopeType: 'SELF', scopeId: s.id }],
    });
    logins.push(login);
    if (logins.length % 250 === 0) console.log(`${logins.length}/${total}`);
  }
}
await Promise.all(Array.from({ length: pool }, worker));

const now = Date.now();
const sitting = await api('POST', `/api/v1/exams/${args.exam}/sittings`, {
  classIds: classes, windowStart: new Date(now - 60_000).toISOString(), windowEnd: new Date(now + 2 * 3600_000).toISOString(), durationMinutes: 60,
});
writeFileSync(out, JSON.stringify({ tenant: args.tenant, sittingId: sitting.id, logins }, null, 1));
console.log(`Seeded ${logins.length} students; sitting ${sitting.id}; wrote ${out}`);
