import json,sys,collections
r=json.load(open(sys.argv[1])); agg=collections.OrderedDict()
for x in r:
    k=x.get('path')+(' -> '+x['final'] if x.get('final') else ''); s=agg.setdefault(k,set()); w=x.get('w')
    if x.get('error'): s.add(f'[{w}] ERROR {x["error"]}')
    if (x.get('status') or 0)>=400: s.add(f'HTTP {x["status"]}')
    if (x.get('overflow') or 0)>1: s.add(f'[{w}] PAGE OVERFLOW +{x["overflow"]}')
    for kind in ('wide','spill','clipped','tiny','small','wrap','broken'):
        for v in x.get(kind,[]): s.add(f'[{w}] {kind}: {v}')
    for v in x.get('errors',[]): s.add(f'console: {v}')
for k,s in agg.items():
    if s: print(k); [print('   ',v) for v in sorted(s)]
