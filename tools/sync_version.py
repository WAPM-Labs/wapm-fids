"""From repo root: change release.json version then run python tools/sync_version.py."""
import hashlib
import json
import re
import sys
from pathlib import Path

p = Path('release.json')
m = json.loads(p.read_bytes())
v = m['version']
pattern = r'\d+\.\d+\.\d+(?:-(?:rc|alpha|beta)\.\d+)?'
if not re.fullmatch(pattern, v):
    sys.exit('Invalid version')
count = str(len(m['files']))
changes = {}
for name in ['README.md','README.zh-CN.md','docs/brand/version.svg','docs/TEST-SHARED.md',
             'app/Install.php','app/Console.php','app/Fids.php']:
    path = Path(name)
    old = path.read_text(encoding='utf-8')
    prefix = {
        'app/Fids.php': r'(?<=ce-)',
        'app/Console.php': r"(?<=VERSION=')",
        'app/Install.php': r'(?<=WAPM FIDS · )',
        'docs/brand/version.svg': r'(?<=>)',
        'docs/TEST-SHARED.md': r'(?:(?<=CE-v)|(?<=Shared ZIP · ))',
    }.get(name, r'(?<=v)')
    text, matches = re.subn(prefix + pattern, v, old)
    if not matches:
        sys.exit('Missing version in '+name)
    text = re.sub(r'\d+(?= (?:distributed files|file entries|个应用|项文件校验))', count, text)
    if name.endswith('.svg'):
        text = re.sub(r'>(RC|CE|ALPHA|BETA)<','>'+(v.split('-')[1].split('.')[0].upper() if '-' in v else 'CE')+'<',text)
    if text != old:
        changes[path] = text
if '--check' in sys.argv:
    if changes:
        sys.exit('Run python tools/sync_version.py: '+str(list(changes)))
else:
    for path,text in changes.items():
        path.write_bytes(text.encode())
    for name in ['app/Install.php','app/Console.php','app/Fids.php']:
        m['files'][name] = hashlib.sha256(Path(name).read_bytes()).hexdigest()
    p.write_bytes(json.dumps(m,indent=2).encode())
