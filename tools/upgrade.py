"""Pin a verified Shared archive and allow only compatible, additive overlays."""
import hashlib
import json
import re
import sys
import zipfile
from pathlib import Path, PurePosixPath

BASE = Path(__file__).with_name('upgrade-base.json')


def order(v):
    match = re.fullmatch(r'(\d+)\.(\d+)\.(\d+)(?:-(alpha|beta|rc)\.(\d+))?', v)
    if not match:
        raise ValueError('Invalid version')
    a,b,c,phase,num = match.groups()
    return int(a),int(b),int(c),['alpha','beta','rc',None].index(phase),int(num or 0)


def plan(out, version):
    old = json.loads(BASE.read_bytes())
    if order(old['version']) >= order(version):
        raise ValueError('Upgrade target must be newer')
    before = old['files']
    if before.keys() - out.keys():
        raise ValueError('Removed files require a migration plan')
    delta = {}
    for name,data in out.items():
        if hashlib.sha256(data).hexdigest() == before.get(name):
            continue
        if not (name.startswith(('_private/app/','_private/lang/','assets/')) or
                name in ('_private/release.json','NOTICE.md','LICENSE')):
            raise ValueError('Migration or layout review required: '+name)
        if '..' in PurePosixPath(name).parts or '\\' in name or ':' in name or '.htaccess' in name:
            raise ValueError('Invalid overlay path')
        delta[name] = data
    return old['version'],delta


if __name__ == '__main__':
    archive,expected = sys.argv[1:]
    if hashlib.sha256(Path(archive).read_bytes()).hexdigest()!=expected.lower():
        sys.exit('Wrong archive checksum')
    with zipfile.ZipFile(archive) as z:
        v=json.loads(z.read('htdocs/_private/release.json'))['version']
        order(v)
        files={}
        for name in sorted(z.namelist()):
            if not name.startswith('htdocs/') or name[7:] in files:
                sys.exit('Unexpected Shared layout')
            files[name[7:]]=hashlib.sha256(z.read(name)).hexdigest()
    BASE.write_bytes((json.dumps(dict(version=v,files=files),indent=2)+'\n').encode())
