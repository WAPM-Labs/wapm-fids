"""Rebuild the release from the source checkout and validate the shared layout."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import zipfile

root = Path(__file__).resolve().parents[1]
def check(condition, message):
    if not condition:
        raise SystemExit(message)

subprocess.run([sys.executable, 'tools/release.py', '--build'], cwd=root, check=True)
source = json.loads((root / 'release.json').read_text())
version = source['version']
for file in ('app/Console.php', 'app/Fids.php'):
    check(version in (root / file).read_text(), 'Unexpected version in '+file)
with zipfile.ZipFile(root / 'dist' / f'WAPM-FIDS-CE-v{version}-Shared.zip') as archive:
    check(archive.testzip() is None, 'Invalid archive')
    def read(name):
        return archive.read('htdocs/'+name)
    shared = json.loads(read('_private/release.json'))
    check(shared['version'] == version and shared['files'].keys() == source['files'].keys(), 'Manifest mismatch')
    expected = {'LICENSE','NOTICE.md','_private/release.json','_private/.htaccess',
                '_private/config/config.example.php','_private/check.txt','_private/storage/.gitkeep'}
    for name, digest in shared['files'].items():
        target = name[7:] if name.startswith('public/') else '_private/'+name
        expected.add(target)
        check(hashlib.sha256(read(target)).hexdigest() == digest, target)
        if target not in ('index.php','.htaccess'):
            check(digest == source['files'][name], 'Source mismatch: '+target)
    check(sorted(archive.namelist()) == sorted('htdocs/'+n for n in expected), 'Unexpected package contents')
    check(b'Require all denied' in read('_private/.htaccess'), 'Private denial rule missing')
    check(b'RewriteRule ^_private(/|$) - [F,NC,L]' in read('.htaccess'), 'Rewrite rule missing')
    for file in ('LICENSE','NOTICE.md'):
        check(read(file) == (root / file).read_bytes(), file)
    check(b'AGPL-3.0-only' in read('NOTICE.md') and b'Kazuhiko Arase' in read('assets/QR-LICENSE.txt'), 'Notice missing')
    print(version, len(shared['files']), 'manifest entries verified')

subprocess.run([sys.executable,'tools/sync_version.py','--check'],cwd=root,check=True)
baseline=json.loads((root/'tools/upgrade-base.json').read_bytes())
if version == '0.9.0':
    check(baseline is None, 'Unexpected upgrade baseline')
    check(not list((root/'dist').glob('*-Upgrade.zip')), 'Unexpected upgrade archive in dist')
    print('First public release: Shared only')
    sys.exit(0)
previous=baseline['version']
before=baseline['files']
with zipfile.ZipFile(root/'dist'/f'WAPM-FIDS-CE-v{version}-from-v{previous}-Upgrade.zip') as upgrade:
    check(upgrade.testzip() is None,'Invalid delta')
    for path in upgrade.namelist():
        check(path.startswith('htdocs/'),'Unexpected path')
        before[path[7:]]=hashlib.sha256(upgrade.read(path)).hexdigest()
with zipfile.ZipFile(root/'dist'/f'WAPM-FIDS-CE-v{version}-Shared.zip') as full:
    check(before=={n[7:]:hashlib.sha256(full.read(n)).hexdigest() for n in full.namelist()},'Upgrade mismatch')
print(previous,'overlay verified')
