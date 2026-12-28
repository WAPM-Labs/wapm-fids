"""Verify the RC source tree. With --build, package a clean shared-host install."""
import argparse,hashlib,json,sys,zipfile
from pathlib import Path
base=Path(__file__).resolve().parents[1]
parser=argparse.ArgumentParser(description=__doc__)
parser.add_argument('--build',action='store_true')
args=parser.parse_args()
manifest=json.loads((base/'release.json').read_text())
def digest(data):
    return hashlib.sha256(data).hexdigest()
files={}
for name in manifest['files']:
    p=base/name
    if not p.resolve().is_relative_to(base) or p.is_symlink() or not p.is_file():
        sys.exit('Missing or invalid path: '+name)
    files[name]=p.read_bytes()
    if digest(files[name])!=manifest['files'][name]:
        sys.exit('Changed file: '+name)
for folder in ['app','public','database','lang']:
    for path in (base/folder).rglob('*'):
        if path.is_file() and path.relative_to(base).as_posix() not in files:
            sys.exit('Unlisted: '+str(path))
print(manifest['version'],len(files),'verified')
if not args.build:
    sys.exit(0)
out={}
for name,data in files.items():
    if name.startswith('public/'):
        name=name[7:]
    else:
        name='_private/'+name
    if name=='index.php':
        if data.count(b'$base=dirname(__DIR__);')!=1:
            sys.exit('Unexpected document root')
        data=data.replace(b'$base=dirname(__DIR__);',b"$base=__DIR__.'/_private';")
    if name=='.htaccess':
        data=data.replace(b'RewriteEngine On\n',b'RewriteEngine On\nRewriteRule ^_private(/|$) - [F,NC,L]\n')
        if b'[F,NC,L]' not in data:
            sys.exit('Missing private directory rule')
    out[name]=data
for k in manifest['files']:
    manifest['files'][k]=digest(out[k[7:] if k.startswith('public/') else '_private/'+k])
out['_private/release.json']=json.dumps(manifest,indent=2).encode()
out['_private/.htaccess']=b'Require all denied\n'
out['_private/storage/.gitkeep']=b''
out['_private/config/config.example.php']=(base/'config/config.example.php').read_bytes()
out['_private/check.txt']=(base/'tools/check.txt').read_bytes()
out['LICENSE']=(base/'LICENSE').read_bytes()
out['NOTICE.md']=(base/'NOTICE.md').read_bytes()
from upgrade import plan
packages = [('Shared', out)]
if manifest['version'] == '0.9.0':
    if json.loads((base/'tools/upgrade-base.json').read_bytes()) is not None:
        sys.exit('First public release must have a null upgrade base')
else:
    previous,delta=plan(out,manifest['version'])
    packages.append(('from-v'+previous+'-Upgrade',delta))
dest=base/'dist'
dest.mkdir(exist_ok=True)
prefix='WAPM-FIDS-CE-v'+manifest['version']
for suffix,items in packages:
    path=dest/(prefix+'-'+suffix+'.zip')
    with zipfile.ZipFile(path,'w') as archive:
        for name in sorted(items):
            entry=zipfile.ZipInfo('htdocs/'+name,(2020,1,1,0,0,0))
            entry.create_system=3
            entry.external_attr=0o100644 << 16
            archive.writestr(entry,items[name],compress_type=zipfile.ZIP_DEFLATED)
    print(path.name,len(items))
