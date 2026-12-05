"""Exercise the anonymous HTTP endpoint against an isolated database and mock market."""
import http.client
import json
import shutil
import socket
import subprocess
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
with tempfile.TemporaryDirectory() as folder:
    site = Path(folder)
    for name in ['src', 'public']:
        shutil.copytree(ROOT / name, site / name)
    (site / 'data').mkdir()
    (site / 'router.php').write_text('''<?php
require __DIR__.'/src/App.php';
MarketData::$factory=fn()=>new class extends Wallex {
 function exchange():string{return 'nobitex';}
 function price(string $symbol):float{return 100;}
};
require __DIR__.'/public/strategy-upload.php';
''', encoding='utf-8')
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(site / 'router.php')],
                              cwd=site, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    def request(method, body=None, headers=None):
        conn = http.client.HTTPConnection('127.0.0.1', port, timeout=5)
        conn.request(method, '/strategy-upload.php', body, headers or {})
        response = conn.getresponse()
        raw = response.read()
        result = (response.status, json.loads(raw) if raw else None, dict(response.getheaders()))
        conn.close()
        return result
    try:
        for _ in range(50):
            try:
                status, result, _ = request('GET')
                break
            except OSError:
                time.sleep(0.1)
        else:
            raise RuntimeError('Test HTTP server did not start')
        assert status == 200 and result['service'] == 'strategy-upload'
        assert result['authentication'] == 'none' and result['owner']['name'] == 'سیدمجتبی اشکوفراز'
        assert request('GET', headers={'Authorization': 'Bearer invalid'})[1]['service'] == 'strategy-upload'
        strategy = json.loads((ROOT / 'example-btc-short.json').read_text(encoding='utf-8'))
        strategy.update(id='public-http-check', exchange='nobitex')
        status, saved, _ = request('POST', json.dumps(strategy), {'Content-Type': 'application/json'})
        assert status == 200 and saved['ok'] and saved['owner']['id'] == result['owner']['id']
        replay = request('POST', json.dumps(strategy), {'Content-Type': 'application/json'})[1]
        assert replay['replayed'] and replay['version'] == saved['version']
        strategy['name'] = 'Updated without authentication'
        updated = request('POST', json.dumps({'strategy': strategy}), {'Content-Type': 'application/json'})[1]
        assert updated['ok'] and updated['version'] != saved['version']
        assert request('POST', '{}', {'Content-Type': 'application/json'})[0] == 400
        assert request('DELETE')[0] == 405
        status, _, headers = request('OPTIONS')
        assert status == 204 and headers['Access-Control-Allow-Origin'] == '*'
        assert len(request('GET')[1]['strategies']) == 1
        print('Anonymous HTTP GET, invalid-token GET, raw POST, wrapped update, replay, owner assignment, validation and CORS passed.')
    finally:
        server.terminate()
        server.wait(timeout=10)
