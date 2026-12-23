<?php
namespace App\Services;

use App\Models\ManagedServer;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Versioned artifacts over the existing SSH connection; no public control API. */
class NetworkTunnelRemote
{
    public function __construct(private readonly SshExecutor $ssh) {}

    /** Inspect the engine actually selected by this tunnel; never install during a check. */
    public function maintenanceStatus(ManagedServer $server,string $engine,string $version): array
    {
        $expected = ['wat_helper'=>hash_file('sha256',base_path('scripts/network-tunnels/wat.py')),'helper'=>hash_file('sha256',base_path('scripts/network-tunnels/host.py')),'binaries'=>[]];
        if ($engine==='wattunnel') {
            $manifest=json_decode(file_get_contents(base_path('wattunnel-dist/manifest.json')),true,32,JSON_THROW_ON_ERROR);
            foreach($manifest['archives'] as $arch=>$entry)$expected['binaries'][$arch]=$entry['binary_sha256'];
        }
        if ($engine==='gost') {
            $manifest=json_decode(file_get_contents(base_path('gost-dist/manifest.json')),true,32,JSON_THROW_ON_ERROR);
            foreach ($manifest['artifacts'][$version] ?? [] as $arch=>$entry) $expected['binaries'][$arch]=$entry['binary_sha256'];
        }
        $script = <<<'PY'
import hashlib,json,pathlib,platform,subprocess,sys,time
expected=json.loads(sys.argv[1]);engine=sys.argv[2];version=sys.argv[3]
def digest(path):
    p=pathlib.Path(path)
    if not p.is_file(): return None
    with p.open('rb') as f: return hashlib.file_digest(f,'sha256').hexdigest() if hasattr(hashlib,'file_digest') else hashlib.sha256(f.read()).hexdigest()
helper=digest('/opt/speedbox-network/host.py')
arch={'x86_64':'amd64','aarch64':'arm64','arm64':'arm64'}.get(platform.machine(),'unsupported')
binary=digest('/opt/speedbox-network/'+('wattun-' if engine=='wattunnel' else 'gost-')+version) if engine in ('gost','wattunnel') else None
compatible=engine not in ('gost','wattunnel') or (expected['binaries'].get(arch) is not None and binary==expected['binaries'][arch])
worker=subprocess.run(['systemctl','is-active','--quiet','speedbox-network-worker.service']).returncode==0
current=helper==expected['helper'] and digest('/opt/speedbox-network/wat.py')==expected['wat_helper'] and compatible and worker
print(json.dumps({'checked_at':int(time.time()),'installed':helper is not None,'compatible':compatible,'up_to_date':current,'version':(version if compatible and binary else 'نصب نشده یا متفاوت') if engine in ('gost','wattunnel') else ('ابزار فعلی' if helper==expected['helper'] else 'ابزار قبلی یا نصب نشده'),'target_version':version if engine in ('gost','wattunnel') else 'ابزار همراه پنل','helper_up_to_date':helper==expected['helper'],'worker_active':worker}))
PY;
        $command=($server->ssh_user==='root'?'':'sudo -n ').'python3 -c '.escapeshellarg($script).' '
            .escapeshellarg(json_encode($expected,JSON_THROW_ON_ERROR)).' '.escapeshellarg($engine).' '.escapeshellarg($version);
        $status=json_decode($this->ssh->run($server,$command,40),true,32,JSON_THROW_ON_ERROR);
        if (!is_array($status) || !array_key_exists('up_to_date',$status)) throw new RuntimeException('وضعیت نسخهٔ ابزار قابل بررسی نبود.');
        return $status;
    }

    public function ensure(ManagedServer $server,string $engine,string $version): void
    {
        if(in_array($engine,['gost','gre'],true))app(TunnelOriginRemote::class)->ensure($server);
        $sudo=$server->ssh_user==='root'?'':'sudo -n ';
        $this->temporary($server,function($dir)use($server,$sudo,$engine,$version){
            $this->ssh->upload($server,base_path('scripts/network-tunnels/host.py'),$dir.'/host.py');
            $this->ssh->upload($server,base_path('scripts/network-tunnels/wat.py'),$dir.'/wat.py');
            $helperHash=hash_file('sha256',base_path('scripts/network-tunnels/host.py'));
            $script='set -eu; command -v python3 >/dev/null; command -v systemctl >/dev/null; test -d /run/systemd/system; '
                .'install -d -m 0700 /etc/speedbox-network /var/lib/speedbox-network; install -d -m 0755 /opt/speedbox-network; '
                .'test "$(sha256sum '.escapeshellarg($dir.'/host.py').' | cut -d " " -f 1)" = '.escapeshellarg($helperHash).'; '
                .'test "$(sha256sum '.escapeshellarg($dir.'/wat.py').' | cut -d " " -f 1)" = '.escapeshellarg(hash_file('sha256',base_path('scripts/network-tunnels/wat.py'))).'; install -m 0600 '.escapeshellarg($dir.'/wat.py').' /opt/speedbox-network/wat.py.new; mv /opt/speedbox-network/wat.py.new /opt/speedbox-network/wat.py; '
                .'install -m 0700 '.escapeshellarg($dir.'/host.py').' /opt/speedbox-network/host.py.new; mv /opt/speedbox-network/host.py.new /opt/speedbox-network/host.py;';
            $this->ssh->run($server,$sudo.'sh -c '.escapeshellarg($script),45);
            if(in_array($engine,['gost','wattunnel'],true))$this->installGost($server,$dir,$sudo,$version,$engine);
            $unit="[Unit]\nDescription=SpeedBox network tunnel monitoring\nAfter=network-online.target\nWants=network-online.target\n[Service]\nType=simple\nExecStart=/usr/bin/python3 /opt/speedbox-network/host.py daemon\nRestart=always\nRestartSec=5\nUMask=0077\n[Install]\nWantedBy=multi-user.target\n";
            $local=tempnam(storage_path('app/private'),'net-unit-');
            try {
                file_put_contents($local,$unit);$this->ssh->upload($server,$local,$dir.'/worker.service');
                $script='set -eu; install -m 0644 '.escapeshellarg($dir.'/worker.service').' /etc/systemd/system/speedbox-network-worker.service; systemctl daemon-reload; systemctl enable speedbox-network-worker.service >/dev/null; systemctl restart speedbox-network-worker.service;';
                $this->ssh->run($server,$sudo.'sh -c '.escapeshellarg($script),45);
            } finally {@unlink($local);}
        });
    }

    private function installGost(ManagedServer $server,string $dir,string $sudo,string $version,string $engine='gost'): void
    {
                $manifest=json_decode(file_get_contents(base_path(($engine==='wattunnel'?'wattunnel':'gost').'-dist/manifest.json')),true,32,JSON_THROW_ON_ERROR);
                $arch=match(trim($this->ssh->run($server,'uname -m',20))){'x86_64'=>'amd64','aarch64','arm64'=>'arm64',default=>throw new RuntimeException('معماری سرور پشتیبانی نمی‌شود.')};
                $entry=($engine==='wattunnel'?($manifest['archives'][$arch]??null):($manifest['artifacts'][$version][$arch]??null))??throw new RuntimeException('بستهٔ این نسخه موجود نیست.');
                $target='/opt/speedbox-network/'.($engine==='wattunnel'?'wattun-':'gost-').$version;
                $current=trim($this->ssh->run($server,$sudo.'sh -c '.escapeshellarg('if [ -f '.$target.' ]; then sha256sum '.$target.' | cut -d " " -f 1; fi'),20));
                if($current!==''&&!hash_equals($entry['binary_sha256'],$current))throw new RuntimeException('فایل نسخه نصب‌شده با بسته بررسی‌شده متفاوت است؛ فایل موجود خودکار جایگزین نشد.');
                if($current==='') {
                    $local = $this->engineArchive($engine, $entry);
                    $this->ssh->upload($server,$local,$dir.'/binary.gz');
                    $archive = escapeshellarg($dir.'/binary.gz');
                    $extract = ($entry['format'] ?? 'gzip') === 'tar.gz' ? 'tar -xOzf '.$archive.' gost' : 'gzip -dc '.$archive;
                    $script='set -eu; test "$(sha256sum '.$archive.' | cut -d " " -f 1)" = '.escapeshellarg($entry['sha256']).'; '
                        .'stage=$(mktemp /opt/speedbox-network/.engine.XXXXXXXX); trap \'rm -f "$stage"\' EXIT; '
                        .$extract.' > "$stage"; '
                        .'test "$(sha256sum "$stage" | cut -d " " -f 1)" = '.escapeshellarg($entry['binary_sha256']).'; '
                        .'chmod 0755 "$stage"; mv "$stage" '.escapeshellarg($target).';';
                    $this->ssh->run($server,$sudo.'sh -c '.escapeshellarg($script),90);
                }
    }

    private function engineArchive(string $engine, array $entry): string
    {
        $bundled = base_path(($engine === 'wattunnel' ? 'wattunnel' : 'gost').'-dist/'.$entry['file']);
        if (is_file($bundled) && hash_file('sha256', $bundled) === $entry['sha256']) return $bundled;
        if ($engine !== 'gost' || ($entry['format'] ?? '') !== 'tar.gz') {
            throw new RuntimeException('صحت بستهٔ موتور تأیید نشد.');
        }

        $cache = storage_path('app/private/gost-dist');
        if (!is_dir($cache) && !@mkdir($cache, 0700, true) && !is_dir($cache)) {
            throw new RuntimeException('مسیر بستهٔ GOST قابل ساخت نیست.');
        }
        $archive = $cache.'/'.$entry['file'];
        if (is_file($archive) && hash_file('sha256', $archive) === $entry['sha256']) return $archive;

        $temporary = tempnam($cache, '.release-');
        if ($temporary === false) throw new RuntimeException('فایل موقت بستهٔ GOST قابل ساخت نیست.');
        try {
            $response = Http::connectTimeout(10)->timeout(60)->withOptions(['sink' => $temporary])->get($entry['source']);
            if (!$response->ok() || hash_file('sha256', $temporary) !== $entry['sha256']) {
                throw new RuntimeException('صحت بستهٔ دریافت‌شدهٔ GOST تأیید نشد.');
            }
            if (!rename($temporary, $archive)) throw new RuntimeException('ذخیرهٔ بستهٔ GOST کامل نشد.');
            return $archive;
        } finally {
            if (is_file($temporary)) unlink($temporary);
        }
    }

    /** Test helper and immutable engine artifacts only: never restart the tunnel daemon. */
    public function ensureProbe(ManagedServer $server,string $engine): void
    {
        $source=base_path('scripts/network-tunnels/probe.py');$hash=hash_file('sha256',$source);
        $watHash=hash_file('sha256',base_path('scripts/network-tunnels/wat.py'));
        $target='/opt/speedbox-network-tests/'.$hash.'-'.substr($watHash,0,16);
        $files=[$target.'/probe.py'=>['sha256'=>$hash],$target.'/wat.py'=>['sha256'=>$watHash]];
        if(in_array($engine,['gost','wattunnel'],true)) {
            $manifest=json_decode(file_get_contents(base_path(($engine==='wattunnel'?'wattunnel':'gost').'-dist/manifest.json')),true,32,JSON_THROW_ON_ERROR);
            $versions=$engine==='gost'?\App\Support\NetworkTunnelRules::VERSIONS:[\App\Support\WatTunnelRules::VERSION];
            foreach($versions as $version) {
                $entries=$engine==='wattunnel'?$manifest['archives']:$manifest['artifacts'][$version];$hashes=[];
                foreach($entries as $arch=>$entry) $hashes[$arch]=$entry['binary_sha256'];
                $files['/opt/speedbox-network/'.($engine==='wattunnel'?'wattun-':'gost-').$version]=['sha256'=>$hashes,'executable'=>true];
            }
        }
        if((new RemoteScriptRunner($this->ssh))->filesCurrent($server,$files,['systemd-run','systemctl'],['/run/systemd/system'])) {
            $this->probe($server,['action'=>'recover']);
            return;
        }
        $sudo=$server->ssh_user==='root'?'':'sudo -n ';
        $this->temporary($server,function($dir)use($server,$sudo,$engine){
            $source=base_path('scripts/network-tunnels/probe.py');$hash=hash_file('sha256',$source);
            $this->ssh->upload($server,$source,$dir.'/probe.py');
            $this->ssh->upload($server,base_path('scripts/network-tunnels/wat.py'),$dir.'/wat.py');
            $target='/opt/speedbox-network-tests/'.$hash.'-'.substr(hash_file('sha256',base_path('scripts/network-tunnels/wat.py')),0,16);
            $script='set -eu; command -v python3 >/dev/null; command -v systemd-run >/dev/null; test -d /run/systemd/system; '
                .'test "$(sha256sum '.escapeshellarg($dir.'/probe.py').' | cut -d " " -f 1)" = '.escapeshellarg($hash).'; '
                .'install -d -m 0755 /opt/speedbox-network '.escapeshellarg($target).'; install -d -m 0700 /var/lib/speedbox-network-tests; '
                .'test "$(sha256sum '.escapeshellarg($dir.'/wat.py').' | cut -d " " -f 1)" = '.escapeshellarg(hash_file('sha256',base_path('scripts/network-tunnels/wat.py'))).'; install -m 0600 '.escapeshellarg($dir.'/wat.py').' '.escapeshellarg($target.'/wat.py').'; '
                .'install -m 0700 '.escapeshellarg($dir.'/probe.py').' '.escapeshellarg($target.'/probe.py').';';
            $this->ssh->run($server,$sudo.'sh -c '.escapeshellarg($script),45);
            if($engine==='wattunnel')$this->installGost($server,$dir,$sudo,\App\Support\WatTunnelRules::VERSION,'wattunnel');
            if($engine==='gost')foreach(\App\Support\NetworkTunnelRules::VERSIONS as $version)$this->installGost($server,$dir,$sudo,$version);
        });
        $this->probe($server,['action'=>'recover']);
    }

    public function probe(ManagedServer $server,array $request): array
    {
        $helper='/opt/speedbox-network-tests/'.hash_file('sha256',base_path('scripts/network-tunnels/probe.py')).'-'.substr(hash_file('sha256',base_path('scripts/network-tunnels/wat.py')),0,16).'/probe.py';
        $command=($server->ssh_user==='root'?'':'sudo -n ').'python3 '.escapeshellarg($helper).' -';
        try{$raw=$this->ssh->run($server,$command,120,json_encode($request,JSON_THROW_ON_ERROR));}
        catch(RuntimeException $error){throw new RuntimeException('اجرای تست شبکه کامل نشد؛ گزارش SSH را بررسی کنید.',0,$error);}
        $reply=json_decode($raw,true,64);
        if(!is_array($reply)||($reply['ok']??false)!==true)throw new RuntimeException($reply['error']??'پاسخ تست شبکه معتبر نیست.');
        return $reply['data'];
    }

    public function call(ManagedServer $server,array $request): array
    {
        // One authenticated connection; compatibility with hosts without SFTP is retained.
        $script=<<<'PY'
import json,subprocess,sys,tempfile
request=json.load(sys.stdin)
with tempfile.NamedTemporaryFile(mode='w',prefix='speedbox-request-',suffix='.json') as f:
    json.dump(request,f);f.flush()
    from pathlib import Path
    argv=['python3','/opt/speedbox-origin/host.py','network',f.name] if Path('/opt/speedbox-origin/host.py').is_file() else ['python3','/opt/speedbox-network/host.py',f.name]
    result=subprocess.run(argv,capture_output=True,text=True)
    sys.stdout.write(result.stdout);sys.stderr.write(result.stderr)
    sys.exit(result.returncode)
PY;
        $command=($server->ssh_user==='root'?'':'sudo -n ').'python3 -c '.escapeshellarg($script);
        $bounded=in_array($request['action']??'', ['delete','status'],true);
        $timeout=$bounded?30:150;
        $invoke=fn()=>$this->ssh->run($server,$command,$timeout,json_encode($request,JSON_THROW_ON_ERROR));
        try {
            $raw=$bounded?$this->ssh->withinBudget(30,$invoke):$invoke();
        } catch(RuntimeException $error) {
            $raw=$error->getMessage();
            if(!is_array(json_decode($raw,true)))throw $error;
        }
        $answer=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if (($answer['ok']??false)!==true || !is_array($answer['data']??null)) throw new RuntimeException('پاسخ ابزار شبکه معتبر نیست.');
        return $answer['data'];
    }

    private function temporary(ManagedServer $server,callable $callback): mixed
    {
        $dir=trim($this->ssh->run($server,'umask 077; mktemp -d /tmp/speedbox-network.XXXXXXXX',20));
        if(!preg_match('~^/tmp/speedbox-network\.[A-Za-z0-9]+$~D',$dir))throw new RuntimeException('مسیر موقت معتبر نیست.');
        try{return $callback($dir);}finally{
            try{$this->ssh->run($server,'rm -f -- '.implode(' ',array_map('escapeshellarg',[$dir.'/host.py',$dir.'/wat.py',$dir.'/probe.py',$dir.'/request.json',$dir.'/binary.gz',$dir.'/worker.service'])).'; rmdir -- '.escapeshellarg($dir),20);}catch(\Throwable){}
        }
    }
}

