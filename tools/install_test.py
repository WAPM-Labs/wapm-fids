"""Run only with an isolated, empty fids_ci database on loopback."""
import http.cookiejar
import json
import os
import re
import secrets
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile
from pathlib import Path


def require(ok, message):
    if not ok:
        raise RuntimeError(message)


def test(root, url, version, count):
    client = urllib.request.build_opener(
        urllib.request.ProxyHandler({}),
        urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(path, data=None, expected=200, target=None):
        body = urllib.parse.urlencode(data).encode() if data else None
        try:
            response = client.open(url + path, body, timeout=15)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            require(response.status == expected, f'{path}: HTTP {response.status}')
            if target:
                require(response.url == url + target, 'Unexpected redirect: '+path)
            return response.read().decode()

    def csrf(html):
        return re.search(r'name="_csrf" value="([^"]+)"', html)[1]

    for lang, title in [('zh','安装 FIDS'),('it','Installa FIDS'),('en','Install FIDS')]:
        page = request('/setup?lang='+lang)
        require(title in page and version in page, 'Setup page: '+lang)
    print('Setup EN/ZH/IT passed')
    config = root/'_private/config'
    key = config/'install-key.php'
    pw = secrets.token_hex(18)
    form = dict(_csrf=csrf(page), token=key.read_text().split('//')[1].strip(),
                host='127.0.0.1', port=os.environ['CI_DB_PORT'], dbname='fids_ci',
                dbuser='fids_ci', dbpass=os.environ['CI_DB_PASSWORD'],
                username='testadmin', password=pw, confirm=pw)
    request('/setup', form, target='/login')
    require(not key.exists() and (config/'config.php').is_file(), 'Installation state')
    login = request('/login')
    request('/login', dict(_csrf=csrf(login),username='testadmin',password=pw),target='/')
    system = request('/system?lang=en')
    for item in (version, f'{count}/{count}', 'Database revision 2'):
        require(item in system, 'System check: '+item)
    request('/setup',expected=404)
    print('Installation, key cleanup, login, manifest and setup lock passed')


with tempfile.TemporaryDirectory() as tmp:
    version = json.loads(Path('release.json').read_bytes())['version']
    with zipfile.ZipFile(f'dist/WAPM-FIDS-CE-v{version}-Shared.zip') as archive:
        archive.extractall(tmp)
    root = Path(tmp)/'htdocs'
    count = len(json.loads((root/'_private/release.json').read_bytes())['files'])
    with socket.socket() as sock:
        sock.bind(('127.0.0.1',0))
        port = sock.getsockname()[1]
    addr = f'127.0.0.1:{port}'
    server = subprocess.Popen(['php','-d','session.save_path='+tmp,'-S',addr,'index.php'],
                              cwd=root,env=dict(os.environ,LOCAL_HTTP='1'))
    try:
        for i in range(60):
            try:
                socket.create_connection(('127.0.0.1',port),timeout=.2).close()
                break
            except OSError:
                time.sleep(.1)
        test(root,'http://'+addr,version,count)
    finally:
        server.terminate()
        server.wait(timeout=5)
