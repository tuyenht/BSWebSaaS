import re,os,glob,html,unicodedata,json,sys
def norm(s):
    s=html.unescape(s); s=unicodedata.normalize('NFC',s).lower()
    s=s.replace('«','').replace('»','').replace('“','').replace('”','').replace('"','').replace("'",'').replace('…','...')
    return re.sub(r'\s+',' ',s).strip()
VI=re.compile('[ăâđêôơưáàảãạấầẩẫậắằẳẵặéèẻẽẹếềểễệíìỉĩịóòỏõọốồổỗộớờởỡợúùủũụứừửữựýỳỷỹỵ]',re.I)
# corpus
parts=[]
for root in ['app','resources','lang','config','routes']:
    for f in glob.glob(f'/home/claude/bswebsaas/{root}/**/*',recursive=True):
        if os.path.isfile(f) and f.endswith(('.php','.js','.json','.css','.md','.ts','.mjs')):
            try: t=open(f,encoding='utf-8').read()
            except: continue
            if f.endswith('.json'):
                try: t+='\n'+'\n'.join(str(v) for v in json.loads(t).values()) if isinstance(json.loads(t),dict) else ''
                except: pass
            parts.append(t)
corpus=norm('\n'.join(parts))

def labels(s):
    s=re.sub(r'<!--.*?-->','',s,flags=re.S)
    s=re.sub(r'<style[^>]*>.*?</style>','',s,flags=re.S)
    out=set()
    scripts=re.findall(r'<script[^>]*>(.*?)</script>',s,flags=re.S)
    body=re.sub(r'<script[^>]*>.*?</script>','',s,flags=re.S)
    for t in re.split(r'<[^>]+>',body): out.add(t)
    for sc in scripts:
        for m in re.finditer(r"'((?:[^'\\\n]|\\.){2,80})'|\"((?:[^\"\\\n]|\\.){2,80})\"|`([^`\n]{2,80})`",sc):
            out.add(m.group(1) or m.group(2) or m.group(3))
    res=set()
    for t in out:
        t=html.unescape(t).strip(' \n\t·:—-–()[]•|/,.;')
        if '{{' in t or '${' in t or '<' in t: continue
        if not VI.search(t): continue
        w=len(t.split())
        if w<1 or w>7 or len(t)>48 or len(t)<3: continue
        if re.search(r'\d{3,}',t): continue
        res.add(t)
    return res
import ahocorasick
allL={}
for f in sorted(glob.glob('b/*.html')): allL[f]=labels(open(f).read())
A=ahocorasick.Automaton()
for L in allL.values():
    for l in L: A.add_word(norm(l),norm(l))
A.make_automaton()
found=set(v for _,v in A.iter(corpus))
rows=[]
for f in sorted(glob.glob('b/*.html')):
    L=allL[f]
    miss=sorted([l for l in L if norm(l) not in found])
    rows.append((os.path.basename(f)[:-5],len(L),len(miss),miss))
json.dump(rows,open('rows.json','w'),ensure_ascii=False,indent=0)
for n,t,m,_ in sorted(rows,key=lambda r:-(r[2]/max(r[1],1))):
    print(f'{n:45s} {t:5d} thiếu {m:5d}  {100-100*m//max(t,1):3d}% có')
