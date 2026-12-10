// AT-9.3: the dashboard and analytics API answers in p95 < 2 s for a tenant with 5,000 students.
//
// Prepare a tenant with 5,000 students and a term of published marks and attendance (for example the tenant seeded by
// seed-exam.mjs after its exam is graded and published), then let the analytics read models catch up (or POST
// /api/v1/analytics/rebuild and wait for the job). Pass the ids to read through the environment; nothing secret is
// stored in the repository:
//
//   k6 run -e BASE_URL=https://staging.example.test -e TOKEN=<branch manager access token> \
//          -e BRANCH_ID=... -e SUBJECT_ID=... -e CLASS_IDS=id1,id2,... -e STUDENT_IDS=id1,id2,... \
//          [-e TEACHER_IDS=...] [-e VUS=50] [-e DURATION=5m] load/k6/dashboards-5000.js
//
// Each virtual user is a member of staff opening dashboards and reports with a short think time, the mix a school
// sees on the morning after results are published.
import http from 'k6/http';
import { check, sleep } from 'k6';
import { Trend } from 'k6/metrics';

const BASE = __ENV.BASE_URL;
const TOKEN = __ENV.TOKEN;
const list = (name) => (__ENV[name] || '').split(',').map((s) => s.trim()).filter(Boolean);
const BRANCH = __ENV.BRANCH_ID;
const SUBJECT = __ENV.SUBJECT_ID;
const CLASSES = list('CLASS_IDS');
const STUDENTS = list('STUDENT_IDS');
const TEACHERS = list('TEACHER_IDS');

const dashboard = new Trend('analytics_dashboard_ms', true);
const report = new Trend('analytics_report_ms', true);

export const options = {
  scenarios: {
    staff: { executor: 'constant-vus', vus: Number(__ENV.VUS || 50), duration: __ENV.DURATION || '5m' },
  },
  thresholds: {
    analytics_dashboard_ms: ['p(95)<2000'],
    analytics_report_ms: ['p(95)<2000'],
    http_req_failed: ['rate<0.01'],
    checks: ['rate>0.99'],
  },
};

export function setup() {
  if (!BASE || !TOKEN || !BRANCH || !SUBJECT || CLASSES.length === 0 || STUDENTS.length === 0) {
    throw new Error('Set BASE_URL, TOKEN, BRANCH_ID, SUBJECT_ID, CLASS_IDS and STUDENT_IDS');
  }
}

const params = { headers: { Authorization: `Bearer ${TOKEN}`, 'Accept-Language': 'ar' }, timeout: '30s' };
const pick = (a) => a[Math.floor(Math.random() * a.length)];

function get(path, trend, name) {
  const res = http.get(`${BASE}${path}`, Object.assign({ tags: { name } }, params));
  trend.add(res.timings.duration);
  check(res, { [`${name} 200`]: (r) => r.status === 200 });
}

export default function () {
  const roll = Math.random();
  if (roll < 0.25) get(`/api/v1/dashboards/branch?scopeId=${BRANCH}`, dashboard, 'dashboard-branch');
  else if (roll < 0.40) get('/api/v1/dashboards/institution', dashboard, 'dashboard-institution');
  else if (roll < 0.60) get(`/api/v1/dashboards/class?scopeId=${pick(CLASSES)}`, dashboard, 'dashboard-class');
  else if (roll < 0.75) get(`/api/v1/analytics/subjects?subjectId=${SUBJECT}&periodKind=RANGE`, report, 'subject-analytics');
  else if (roll < 0.90) get(`/api/v1/analytics/students/${pick(STUDENTS)}/subjects?periodKind=RANGE`, report, 'student-subjects');
  else if (TEACHERS.length > 0 && roll < 0.95) get(`/api/v1/analytics/teachers/${pick(TEACHERS)}/evaluation?periodKind=RANGE`, report, 'teacher-evaluation');
  else get(`/api/v1/analytics/early-warnings?classId=${pick(CLASSES)}`, report, 'early-warnings');
  sleep(1 + Math.random() * 2);
}
