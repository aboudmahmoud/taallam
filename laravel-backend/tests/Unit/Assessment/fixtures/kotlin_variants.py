# Independent line-by-line transcription of backend/.../assessment/internal/Variants.kt and Online.kt variantFor,
# with Kotlin Long (signed 64-bit, wrapping) semantics. Used only to compute expected vectors for the PHP port.
import json, sys
M = (1 << 64) - 1
def s64(x): x &= M; return x - (1 << 64) if x >> 63 else x
def ushr(x, n): return (x & M) >> n

class SplitMix64:
    def __init__(self, seed): self.state = s64(seed)
    def next(self):
        self.state = s64(self.state + -0x61c8864680b583eb)
        z = self.state
        z = s64((z ^ ushr(z, 30)) * -0x40a7b892e31b1a47)
        z = s64((z ^ ushr(z, 27)) * -0x6b2fb644ecceee15)
        return s64(z ^ ushr(z, 31))
    def nextInt(self, bound):
        assert bound > 0
        LMAX = (1 << 63) - 1
        limit = LMAX - (LMAX % bound)
        while True:
            r = ushr(self.next(), 1)
            if r < limit: return r % bound
    def shuffled(self, items):
        out = list(items)
        for i in range(len(out) - 1, 0, -1):
            j = self.nextInt(i + 1)
            out[i], out[j] = out[j], out[i]
        return out

LABELS = ["A", "B", "C", "D", "E", "F"]
def seedOf(examSeed, label): return SplitMix64(s64(examSeed ^ s64((LABELS.index(label) + 1) * 0x2545F4914F6CDD1D))).next()

def shuffleExcept(rng, n, fixed):
    movable = [i for i in range(n) if i not in fixed]
    it = iter(rng.shuffled(movable))
    return [i if i in fixed else next(it) for i in range(n)]

def shuffleNotIdentity(rng, n):
    identity = list(range(n))
    if n < 2: return identity
    for _ in range(8):
        p = rng.shuffled(identity)
        if p != identity: return p
    return identity[1:] + identity[:1]

def build(label, seed, inp, sq, so):
    rng = SplitMix64(seed); original = label == LABELS[0]
    groups = {}
    for q in inp: groups.setdefault(q['sectionId'], []).append(q)
    ordered = [q for qs in groups.values() for q in (rng.shuffled(qs) if (not original and sq) else qs)]
    questions, key = [], []
    for i, q in enumerate(ordered):
        n = i + 1; t = q['type']
        if t in ('SINGLE_CHOICE', 'MULTIPLE_CHOICE'):
            perm = shuffleExcept(rng, q['optionCount'], set(q.get('fixedOptions', []))) if (not original and so) else list(range(q['optionCount']))
            questions.append({'id': q['examQuestionId'], 'number': n, 'options': perm, 'items': []})
            key.append({'number': n, 'id': q['examQuestionId'], 'correct': [k for k in range(len(perm)) if perm[k] in set(q.get('correctOptions', []))], 'sequence': []})
        elif t == 'MATCHING':
            perm = rng.shuffled(list(range(q['itemCount'])))
            questions.append({'id': q['examQuestionId'], 'number': n, 'options': [], 'items': perm})
            key.append({'number': n, 'id': q['examQuestionId'], 'correct': [], 'sequence': [perm.index(l) for l in range(q['itemCount'])]})
        elif t == 'ORDERING':
            perm = shuffleNotIdentity(rng, q['itemCount'])
            questions.append({'id': q['examQuestionId'], 'number': n, 'options': [], 'items': perm})
            key.append({'number': n, 'id': q['examQuestionId'], 'correct': [], 'sequence': [perm.index(c) for c in range(q['itemCount'])]})
        else:
            questions.append({'id': q['examQuestionId'], 'number': n, 'options': [], 'items': []})
            key.append({'number': n, 'id': q['examQuestionId'], 'correct': [], 'sequence': []})
    return {'label': label, 'seed': seed, 'questions': questions, 'key': key}

def generate(examSeed, count, inp, sq, so): return [build(l, seedOf(examSeed, l), inp, sq, so) for l in LABELS[:count]]

def studentVariant(seed, uuid, nLabels):
    h = uuid.replace('-', '')
    msb = s64(int(h[:16], 16)); lsb = s64(int(h[16:], 16))
    return SplitMix64(s64(seed ^ msb ^ s64(lsb * 31))).nextInt(nLabels)

if __name__ == '__main__':
    cases = json.load(sys.stdin)
    out = []
    for c in cases:
        out.append({'variants': generate(c['seed'], c['count'], c['input'], c['sq'], c['so']),
                    'students': [studentVariant(c['seed'], u, c['count']) for u in c['students']]})
    print(json.dumps(out))
