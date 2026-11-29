"""Provision a private Xray client over verified FTPS; never log subscription credentials."""
import base64
import ftplib
import hashlib
import io
import json
import os
from pathlib import Path
import ssl
import time
import urllib.parse
import urllib.request
import urllib.error
import uuid
import zipfile

XRAY_URL = 'https://github.com/XTLS/Xray-core/releases/download/v26.11.9/Xray-linux-64.zip'
XRAY_SHA256 = 'b651f7e1d9966ee2c1b1ee1bf8b52c72771824d3065dce96bbc8bcc19ed95f82'


def decode64(value):
    return base64.b64decode(value + '=' * (-len(value) % 4)).decode('utf-8')


def subscription_nodes(text):
    if '://' not in text:
        text = decode64(text.strip())
    nodes = []
    for line in text.splitlines():
        try:
            uri = urllib.parse.urlsplit(line.strip())
            if uri.scheme == 'vmess':
                d = json.loads(decode64(line.split('://', 1)[1]))
                protocol, host, port = 'vmess', d['add'], int(d['port'])
                user = {'id': str(uuid.UUID(d['id'])), 'alterId': int(d.get('aid', 0)), 'security': d.get('scy') or 'auto'}
                net, security = d.get('net', 'tcp'), d.get('tls') or 'none'
                server_name, fingerprint, alpn = d.get('sni') or d.get('host'), d.get('fp') or 'chrome', d.get('alpn', '')
                path, transport_host, mode, extra = d.get('path') or '/', d.get('host', ''), 'auto', {}
            elif uri.scheme == 'vless':
                q = dict(urllib.parse.parse_qsl(uri.query))
                protocol, host, port = 'vless', uri.hostname, uri.port
                user = {'id': str(uuid.UUID(uri.username)), 'encryption': q.get('encryption', 'none')}
                if q.get('flow'):
                    user['flow'] = q['flow']
                net, security = q.get('type', 'tcp'), q.get('security', 'none')
                server_name, fingerprint, alpn = q.get('sni') or q.get('host'), q.get('fp') or 'chrome', q.get('alpn', '')
                path, transport_host, mode = q.get('path') or '/', q.get('host', ''), q.get('mode', 'auto')
                extra = json.loads(q.get('extra') or '{}')
            else:
                continue
            # The supplied subscription uses TLS over WS/XHTTP. Skip unsupported transports explicitly.
            if net not in ('ws', 'xhttp', 'tcp') or security != 'tls' or not host or not port or not 1 <= port <= 65535:
                continue
            stream = {'network': net, 'security': 'tls', 'tlsSettings': {
                'serverName': server_name or host, 'fingerprint': fingerprint, 'allowInsecure': False}}
            if alpn:
                stream['tlsSettings']['alpn'] = alpn.split(',')
            if net == 'ws':
                stream['wsSettings'] = {'path': path, 'headers': {'Host': transport_host or server_name or host}}
            elif net == 'xhttp':
                stream['xhttpSettings'] = {'path': path, 'host': transport_host or server_name or host, 'mode': mode, 'extra': extra}
            node = {'protocol': protocol, 'tag': 'subscription',
                    'settings': {'vnext': [{'address': host, 'port': port, 'users': [user]}]}, 'streamSettings': stream}
            if node not in nodes:
                nodes.append(node)
        except (ValueError, KeyError, TypeError, UnicodeError):
            continue
    if not nodes or len(nodes) > 200:
        raise ValueError('Subscription has no supported TLS nodes or exceeds the node limit')
    return nodes


def fetch(url, limit):
    request = urllib.request.Request(url, headers={'User-Agent': 'v2rayNG/1.9.46', 'Accept': '*/*'})
    with urllib.request.urlopen(request, timeout=40) as response:
        payload = response.read(limit + 1)
        if len(payload) > limit:
            raise ValueError('Download size limit exceeded')
        return payload


def provision():
    subscription = os.environ['CANDLE_PROXY_SUBSCRIPTION']
    if urllib.parse.urlsplit(subscription).scheme != 'https':
        raise ValueError('Subscription must use HTTPS')
    try:
        nodes = subscription_nodes(fetch(subscription, 2 * 1024 * 1024).decode('utf-8-sig'))
    except Exception as error:
        # urllib exceptions can contain the private subscription URL.
        kind = ('HTTP ' + str(error.code)) if isinstance(error, urllib.error.HTTPError) else type(error).__name__
        raise RuntimeError('Could not download or parse the private subscription (' + kind + ')') from None
    archive = fetch(XRAY_URL, 80 * 1024 * 1024)
    if hashlib.sha256(archive).hexdigest() != XRAY_SHA256:
        raise ValueError('Xray release digest mismatch')
    binary = zipfile.ZipFile(io.BytesIO(archive)).read('xray')
    ftp = ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=40)
    marker = 'candle-proxy-check-' + uuid.uuid4().hex + '.php'
    token = uuid.uuid4().hex
    uploaded = False
    staging = 'config/candle-proxy/staging-' + uuid.uuid4().hex
    staging_created = False
    root = os.environ.get('FTP_REMOTE_DIR', '/public_html').rstrip('/')
    if not root.startswith('/') or '..' in root.split('/') or not root:
        raise ValueError('Explicit non-root FTP directory required')

    def put(path, data, mode=None):
        temporary = path + '.upload-' + uuid.uuid4().hex
        ftp.storbinary('STOR ' + temporary, io.BytesIO(data))
        if mode:
            ftp.sendcmd('SITE CHMOD ' + mode + ' ' + temporary)
        ftp.rename(temporary, path)

    try:
        ftp.connect(os.environ['FTP_HOST'], int(os.environ.get('FTP_PORT', '21')))
        ftp.login(os.environ['FTP_USERNAME'], os.environ['FTP_PASSWORD'])
        ftp.prot_p()
        ftp.cwd(root)
        # Existing build protections must be in place before uploading secrets.
        protection = io.BytesIO()
        ftp.retrbinary('RETR config/.htaccess', protection.write)
        if b'Require all denied' not in protection.getvalue():
            raise RuntimeError('Private config directory is not protected')
        put('src/CandleProxy.php', (Path(__file__).resolve().parents[1] / 'src/CandleProxy.php').read_bytes(), '644')
        try:
            ftp.mkd('config/candle-proxy')
        except ftplib.error_perm:
            ftp.cwd('config/candle-proxy')
            ftp.cwd(root)
        put('config/candle-proxy/.htaccess', b'Require all denied\n')
        # Test the new subscription privately before changing a working configuration.
        ftp.mkd(staging)
        staging_created = True
        put(staging + '/xray', binary, '700')
        put(staging + '/nodes.json', json.dumps(nodes).encode(), '600')
        # A short-lived authenticated check can only download a fixed public market.
        payload = ("<?php if(!hash_equals('" + token + "', $_SERVER['HTTP_X_PROBE_TOKEN']??'')){http_response_code(404);exit;} "
                   + "$staging=__DIR__.'/' . '" + staging + "';" + r"""
header('Content-Type: application/json');
define('CANDLE_DOWNLOADER_TEST',true);
require __DIR__.'/public/candle-downloader.php';
require_once __DIR__.'/src/CandleProxy.php';
// Recover only orphaned, stale Xray children belonging to this installation.
$recovered=0;
if(function_exists('posix_geteuid')&&function_exists('posix_kill')) {
    $base=realpath(__DIR__.'/config/candle-proxy');
    foreach(glob('/proc/[0-9]*',GLOB_ONLYDIR)?:[] as $proc) {
        if(@fileowner($proc)!==posix_geteuid())continue;
        $exe=preg_replace('/ \\(deleted\\)$/','',@readlink($proc.'/exe')?:'');
        if($exe!==$base.'/xray'&&!preg_match('~^'.preg_quote($base,'~').'/staging-[a-f0-9]{32}/xray$~D',$exe))continue;
        if(!preg_match('/^PPid:\\s+1$/m',@file_get_contents($proc.'/status')?:''))continue;
        $args=explode("\\0",@file_get_contents($proc.'/cmdline')?:'');
        $i=array_search('-c',$args,true);$file=$i===false?'':($args[$i+1]??'');
        if(dirname($file)!==dirname($exe)||!preg_match('/^request-[a-zA-Z0-9]+\\.json$/D',basename($file)))continue;
        $mtime=@filemtime($file);
        if($mtime!==false&&$mtime<time()-180&&posix_kill((int)basename($proc),15))$recovered++;
    }
    if($recovered)usleep(250000);
}
try {
    $u=historyUrl('binance','BTCUSDT','15',time(),$exchanges,$frames);
    $raw=CandleProxy::get($u,$staging);
    if($raw['status']!==200||$raw['body']===false)throw new RuntimeException('upstream');
    $r=normalizeBinanceKlines($raw['body'],'15',time(),$frames);
    $p=json_decode($r['json'],true,512,JSON_THROW_ON_ERROR);
    echo json_encode(['ok'=>true,'candles'=>count($p['t']),'market_type'=>$r['info']['market_type'],'recovered'=>$recovered]);
} catch(Throwable $e){
    $pipes=[];$p=proc_open([$staging.'/xray','version'],[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $version=is_resource($p)?substr(stream_get_contents($pipes[1]),0,120):'not started';
    $runtime=is_resource($p)?substr(stream_get_contents($pipes[2]),0,3000):'';
    if(is_resource($p)){fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);}else{$exit=-1;}
    http_response_code(502);echo json_encode(['ok'=>false,'error'=>$e->getMessage(),'xray_version'=>$version,'xray_runtime_error'=>$runtime,'exit'=>$exit,'recovered'=>$recovered]);
}
""").encode()
        put(marker, payload, '644')
        uploaded = True
        opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))
        url = os.environ['SITE_URL'].rstrip('/') + '/' + marker
        for attempt in range((len(nodes) + 5) // 6):
            try:
                with opener.open(urllib.request.Request(url, headers={'X-Probe-Token': token}), timeout=65) as response:
                    result = json.load(response)
                if result.get('ok') is True and result.get('market_type') == 'futures' and result.get('candles', 0) > 0:
                    print('Host Xray verified:', result['candles'], 'closed Futures candles;', len(nodes), 'private subscription nodes; recovered:', result.get('recovered', 0))
                    break
            except (OSError, ValueError) as error:
                if attempt == 0 and isinstance(error, urllib.error.HTTPError):
                    try:
                        detail = json.loads(error.read())
                        print('Host check:', {k: detail.get(k) for k in ['error', 'xray_version', 'xray_runtime_error', 'exit', 'recovered']}, flush=True)
                    except ValueError:
                        print('Host check returned non-JSON HTTP', error.code, flush=True)
                print('Testing next subscription nodes on host:', attempt + 1, flush=True)
                time.sleep(1)
        else:
            raise RuntimeError('No subscription node could reach Binance from this host')
        # Atomic file promotion; a failed check leaves the old proxy configuration intact.
        ftp.rename(staging + '/xray', 'config/candle-proxy/xray')
        ftp.rename(staging + '/nodes.json', 'config/candle-proxy/nodes.json')
        candidate_state = 'data/' + staging.rsplit('/', 1)[1] + '.json'
        state = io.BytesIO()
        ftp.retrbinary('RETR ' + candidate_state, state.write)
        put('data/candle-proxy-state.json', state.getvalue(), '600')
        put('config/candle-downloader.local.php', b"<?php return ['managed_proxy'=>true];\n", '600')
        # Verify the main strategy provider against live data using an isolated in-memory DB.
        if (Path(__file__).resolve().parents[1] / 'src/BinanceFuturesMarketDataProvider.php').is_file():
            integration = ("<?php if(!hash_equals('" + token + "',$_SERVER['HTTP_X_PROBE_TOKEN']??'')){http_response_code(404);exit;} " + r"""
header('Content-Type: application/json');
function db():PDO {static $db;return $db??=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}
function encode($v):string{return json_encode($v,JSON_THROW_ON_ERROR);}
require __DIR__.'/src/MarketData.php';require __DIR__.'/src/Wallex.php';require __DIR__.'/src/Indicators.php';
require __DIR__.'/src/BinanceMarketDataProvider.php';require __DIR__.'/src/BinanceFuturesMarketDataProvider.php';
try{$api=new BinanceFuturesMarketDataProvider(null,null,microtime(true)+30);$price=$api->price('BTCUSDT');$counts=[];
foreach(['15m'=>900,'1h'=>3600,'4h'=>14400] as $tf=>$step){$end=intdiv(time(),$step)*$step;$counts[$tf]=count($api->candles('BTCUSDT',$tf,$end-3*$step,$end));}
echo encode(['ok'=>$price>0&&$api->exchange()==='binance','provider'=>$api->exchange(),'candles'=>$counts]);
}catch(Throwable $e){http_response_code(502);echo encode(['ok'=>false,'error'=>$e->getMessage()]);}
""").encode()
            put(marker, integration, '644')
            with opener.open(urllib.request.Request(url, headers={'X-Probe-Token': token}), timeout=45) as response:
                verified = json.load(response)
            if verified.get('ok') is not True or set(verified.get('candles', {}).values()) != {3}:
                raise RuntimeError('Main Futures strategy provider failed its live host check')
            print('Main strategy Futures provider verified: ticker and native 15m/1h/4h candles; no production DB access.')
        for path in ['config/candle-proxy/nodes.json', 'config/candle-downloader.local.php', 'config/candle-proxy/xray']:
            try:
                opener.open(os.environ['SITE_URL'].rstrip('/') + '/' + path, timeout=15)
            except urllib.error.HTTPError as e:
                if e.code in (403, 404):
                    continue
            raise RuntimeError('Private proxy files must not be accessible over HTTP')
    finally:
        if uploaded:
            ftp.delete(marker)
        if staging_created:
            for path in [staging + '/xray', staging + '/nodes.json', 'data/' + staging.rsplit('/', 1)[1] + '.json']:
                try:
                    ftp.delete(path)
                except ftplib.error_perm:
                    pass
            ftp.rmd(staging)
        ftp.close()


if __name__ == '__main__':
    provision()
