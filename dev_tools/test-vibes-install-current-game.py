#!/usr/bin/env python3
# requires: container
"""Issue 161: real Steam stable -> normal Vibes install -> build/package/re-harvest.

Run from a checkout on the large workspace disk (no source overlays):
  PHV_VIBES_TEST_IMAGE=repository@sha256:<64 hex digits> \
    PHV_VIBES_TEST_KEEP=1 python3 dev_tools/test-vibes-install-current-game.py

Environment / options:
  PHV_VIBES_TEST_IMAGE       Required exact candidate digest, already present locally.
  PHV_VIBES_GAME_VOLUME      Read-only seed, default phv-vibes-current-game-e2e-data.
                            Only games/valheim/worlds/currentstable/game is copied.
  PHV_VIBES_BASELINE_IMAGE   Optional exact original image for --phase retry/all:
    theoriginalbrian/phvalheim-server@sha256:925c68966570452658a22eeda3d1aa74a7eddabd27a6ee7d5ac5e73d15842009
  PHV_VIBES_TEST_KEEP=1      Keep candidate fixtures running for independent browser
                            review, even on failure. All data/evidence always retained.
  --phase all|clean|retry    Default all. Each phase starts a NEW isolated data volume.
                            Without baseline, retry uses a missing required assembly.
  --artifacts-dir PATH      Existing large-disk parent (default checkout); creates a
                            unique evidence directory. Never place on small /tmp.
  --data-dir PATH           Existing large-disk parent for unique bind-backed named
                            data volumes, with dedicated local Docker logs volumes.
                            Default uses Docker's normal volume storage throughout.
  --job-timeout SECONDS     Default 14400; minimum 7200 (decompile alone allows 2400).
  --steam-timeout SECONDS   Default 2400; each fixture validates CURRENT Steam stable.

No operator container, credentials, source edits, AI turns, or existing Vibes state.
Only the shipped analytics no-op is mounted over image code, before every start.
Baseline and candidate share ONLY the retry fixture's newly created data/logs volumes;
the baseline is stopped before candidate startup and retained for evidence.
With --data-dir, /opt/stateful/logs uses a dedicated local volume to avoid NFS
root-squash close-on-chown artifacts; heavy Steam/Build Pak data stays bind-backed.
The seed's primary-data logs directory is unused by baseline/candidate containers.
Default teardown stops owned containers, never deletes containers or volumes.
HTTP page/bootstrap assertions are not a rendered-browser test: evidence explicitly
leaves independent browser review pending. Game assemblies stay in fixture storage.
"""

import argparse
import hashlib
import io
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time
import traceback
import urllib.error
import urllib.parse
import urllib.request
import uuid
import zipfile

sys.dont_write_bytecode = True

ROOT = Path(__file__).resolve().parents[1]
GAME = '/opt/stateful/games/valheim/worlds/currentstable/game'
MANAGED = GAME + '/valheim_server_Data/Managed'
VIBES = '/opt/stateful/vibes'
LIBS = VIBES + '/libs'
TOOLS = '/opt/stateless/engine/tools/vibes'
OPTIONAL = ['System.Memory.dll', 'System.Runtime.CompilerServices.Unsafe.dll']
REQUIRED = ['netstandard.dll', 'Splatform.dll', 'UnityEngine.AnimationModule.dll',
            'UnityEngine.CoreModule.dll', 'UnityEngine.dll', 'UnityEngine.IMGUIModule.dll',
            'UnityEngine.InputLegacyModule.dll', 'UnityEngine.PhysicsModule.dll',
            'UnityEngine.TextRenderingModule.dll', 'UnityEngine.UI.dll',
            'UnityEngine.UIModule.dll', 'Unity.TextMeshPro.dll', 'assembly_guiutils.dll',
            'assembly_utils.dll', 'assembly_valheim.dll']
MISSING = 'UnityEngine.CoreModule.dll'
BASELINE = ('theoriginalbrian/phvalheim-server@sha256:'
            '925c68966570452658a22eeda3d1aa74a7eddabd27a6ee7d5ac5e73d15842009')
PAK_SHA = 'c1ee44b9ab3c86ecb7532b6bdcf4d5d00dd96a762136862ea50b9a0694aac549'
PHP_LIB = ('require "/opt/stateless/nginx/www/includes/phvalheim-frontend-config.php";'
           'require "/opt/stateless/nginx/www/includes/vibes.php";'
           'require "' + TOOLS + '/lib/build.php";')


def require(condition, message):
    if not condition:
        raise AssertionError(message)


def run(argv, timeout=90, check=True):
    result = subprocess.run(argv, capture_output=True, text=True, timeout=timeout)
    if check and result.returncode:
        raise RuntimeError(f'{argv[:3]} exited {result.returncode}: '
                           f'{result.stdout[-2000:]} {result.stderr[-2000:]}')
    return result


def docker(*args, **kwargs):
    return run(['docker', *args], **kwargs).stdout.strip()


def image_identity(image):
    require(re.fullmatch(r'[^\s]+@sha256:[0-9a-f]{64}', image or ''),
            'Use an exact repository@sha256 digest, not a mutable tag or image ID')
    info = json.loads(docker('image', 'inspect', image))[0]
    require(image.split('@', 1)[1] in [d.split('@', 1)[1] for d in info['RepoDigests']],
            'Requested digest is not in local image RepoDigests; pull it explicitly first')
    return {'reference': image, 'id': info['Id'], 'repo_digests': info['RepoDigests'],
            'created': info['Created'], 'labels': info['Config'].get('Labels') or {}}


class Harness:
    def __init__(self, args):
        from fixture_analytics import docker_args, assert_isolated
        self.analytics_args = docker_args()
        self.assert_analytics = assert_isolated
        self.args = args
        self.run_id = uuid.uuid4().hex[:12]
        self.label = 'phv.vibes.current-game.run=' + self.run_id
        self.out = args.artifacts_dir.resolve() / ('phv-vibes-current-game-' + self.run_id)
        self.out.mkdir(parents=False, exist_ok=False)
        self.containers = []
        self.evidence = {'run': self.run_id, 'status': 'running', 'fixtures': [],
                         'phase': args.phase, 'source_volume': args.game_volume,
                         'checks': [], 'browser': 'pending independent rendered-browser review',
                         'limitations': ['No paid AI/model turn', 'No live game/plugin loading'],
                         'documentation_review': {
                             'issue': 'https://github.com/brianmiller/phvalheim-server/issues/161',
                             'paths': ['CONTRIBUTING.md', 'AGENTS.md', 'CLAUDE.md',
                                       'docs/DEVELOPMENT.md', 'docs/HUGINS-VIBES-DESIGN.md',
                                       'README.md', 'website/docs/index.md',
                                       'website/docs/vibes/setup.md', 'website/docs/play/join.md',
                                       'website/docs/javascripts/client-downloads.js',
                                       'container/nginx/www/admin/hugins_vibes.php'],
                             'result': 'Harness only: no product, portal, download, or release '
                                       'behavior changed. Runtime fix/release guidance belongs '
                                       'to the parent change. Published pages not rendered here.'}}
        self.save()
        print('ARTIFACTS:', self.out, flush=True)

    def save(self):
        (self.out / 'evidence.json').write_text(json.dumps(self.evidence, indent=2) + '\n')

    def record(self, name, value):
        path = self.out / name
        path.write_text(json.dumps(value, indent=2) + '\n')
        return path

    def check(self, label, condition):
        self.evidence['checks'].append({'check': label, 'passed': bool(condition)})
        self.save()
        require(condition, label)
        print('PASS:', label, flush=True)

    def owned(self, name):
        info = json.loads(docker('inspect', name))[0]
        require(info['Config']['Labels'].get('phv.vibes.current-game.run') == self.run_id,
                'Refusing to operate on a container without this run ownership label')
        return info

    def create(self, name, image, volume, extra=(), command=()):
        require(volume != self.args.game_volume, 'Source volume must never be writable')
        docker('create', '--name', name, '--label', self.label, *self.analytics_args,
               '--mount', f'type=volume,source={volume},target=/opt/stateful',
               *extra, image, *command)
        self.containers.append(name)
        info = self.owned(name)
        self.assert_analytics(info)
        require(not any(m['Destination'] == '/var/run/docker.sock' for m in info['Mounts']),
                'Fixture must not have host Docker socket')
        self.save()
        return info

    def stop(self, name):
        if self.owned(name)['State']['Running']:
            docker('stop', '--time', '20', name, timeout=40)

    def finish(self):
        errors = []
        for name in self.containers:
            try:
                self.owned(name)
                log = run(['docker', 'logs', '--tail', '500', name], timeout=30, check=False)
                (self.out / (name + '.docker.log')).write_text(log.stdout + log.stderr)
                if not name.endswith('-seed'):
                    for source, suffix in [(VIBES + '/logs', 'vibes-logs'),
                                           ('/opt/stateful/e2e', 'steam-logs')]:
                        copied = run(['docker', 'cp', name + ':' + source,
                                      str(self.out / (name + '-' + suffix))], timeout=90, check=False)
                        if copied.returncode:
                            (self.out / (name + '-' + suffix + '-unavailable.txt')).write_text(copied.stderr)
                if not self.args.keep:
                    self.stop(name)
            except Exception as exc:
                errors.append(f'{name}: {exc}')
        self.evidence['containers'] = self.containers
        self.evidence['cleanup'] = {'mode': 'kept_running' if self.args.keep else 'stopped_owned',
                                    'data': 'all volumes and containers retained', 'errors': errors}
        self.save()
        print('ARTIFACTS:', self.out, flush=True)
        for fixture in self.evidence['fixtures']:
            print('FIXTURE:', json.dumps(fixture), flush=True)
        require(not errors, 'Could not collect/stop owned fixtures: ' + '; '.join(errors))


class Fixture:
    def __init__(self, harness, phase, image):
        self.h = harness
        self.phase = phase
        self.prefix = 'phv-vibes-' + harness.run_id + '-' + phase
        self.volume = self.prefix + '-data'
        self.logs_volume = None
        self.name = self.prefix
        self.image = image
        self.source = None
        self.meta = {'phase': phase, 'volume': self.volume, 'container': self.name}
        self.h.evidence['fixtures'].append(self.meta)
        require(self.volume not in docker('volume', 'ls', '--format', '{{.Name}}').splitlines(),
                'Refusing to reuse an existing fixture volume: ' + self.volume)
        options = []
        if self.h.args.data_dir is not None:
            directory = self.h.args.data_dir.resolve() / self.volume
            directory.mkdir(mode=0o755, parents=False, exist_ok=False)
            self.meta['data_dir'] = str(directory)
            self.h.save()
            directory.chmod(0o755)
            options = ['--driver', 'local', '--opt', 'type=none', '--opt', 'o=bind',
                       '--opt', 'device=' + str(directory)]
        docker('volume', 'create', '--label', self.h.label, *options, self.volume)
        volume = json.loads(docker('volume', 'inspect', self.volume))[0]
        require((volume.get('Labels') or {}).get('phv.vibes.current-game.run') == self.h.run_id,
                'Fixture volume does not belong to this run')
        if options:
            require(volume['Driver'] == 'local' and volume['Options'] == {
                'type': 'none', 'o': 'bind', 'device': str(directory)},
                'Fixture volume does not use the new data directory')
        self.meta['volume_mountpoint'] = volume['Mountpoint']
        self.h.save()
        if self.h.args.data_dir is not None:
            self.logs_volume = self.prefix + '-logs'
            require(self.logs_volume not in docker('volume', 'ls', '--format', '{{.Name}}').splitlines(),
                    'Refusing to reuse an existing fixture logs volume: ' + self.logs_volume)
            self.meta['logs_volume'] = self.logs_volume
            self.h.save()
            docker('volume', 'create', '--driver', 'local', '--label', self.h.label, self.logs_volume)
            logs_volume = json.loads(docker('volume', 'inspect', self.logs_volume))[0]
            require((logs_volume.get('Labels') or {}).get('phv.vibes.current-game.run') == self.h.run_id,
                    'Fixture logs volume does not belong to this run')
            require(logs_volume['Driver'] == 'local' and not logs_volume.get('Options'),
                    'Fixture logs volume must use normal local Docker storage')
            self.meta['logs_volume_identity'] = logs_volume
            self.meta['logs_storage_note'] = (
                'Dedicated local Docker volume avoids NFS root-squash close-on-chown artifacts; '
                'volume-nocopy preserves the fresh Docker directory mode (0755) for mysql traversal. '
                'Baseline and candidate share this volume; seed logs remain in primary data.')
            self.h.save()

    def exec(self, *argv, user='phvalheim', timeout=90, check=True):
        return docker('exec', '--user', user, self.name, *argv, timeout=timeout, check=check)

    def php(self, code, *args, user='phvalheim'):
        return self.exec('php', '-r', code, *args, user=user)

    def sql(self, query):
        return self.exec('mysql', '-N', '-uroot', 'phvalheim', '-e', query, user='root')

    def file(self, path):
        return self.exec('cat', path)

    def api(self, action, payload=None, endpoint='vibesAPI.php', **params):
        data = None if payload is None else json.dumps(payload).encode()
        url = self.url + '/' + endpoint + '?' + urllib.parse.urlencode({'action': action, **params})
        request = urllib.request.Request(url, data=data, headers={'Content-Type': 'application/json'})
        try:
            with urllib.request.urlopen(request, timeout=30) as response:
                value = json.load(response)
        except urllib.error.HTTPError as exc:
            raise RuntimeError(f'{action}: HTTP {exc.code}: {exc.read().decode()[:1000]}') from exc
        require(value.get('success') is True, f'{action}: {value}')
        return value

    def seed(self):
        helper = self.prefix + '-seed'
        # Copy only depot-shaped files, never world saves, Steam identities, mods or Vibes.
        code = r'''
        $src='/seed/games/valheim/worlds/currentstable/game';
        $dst=$argv[1];
        if (!is_dir($src) || is_dir('/opt/stateful/vibes')) exit(2);
        // Bind/NFS fixtures can inherit 0770 despite umask; MySQL needs to traverse logs.
        // Prepare only this fresh fixture, retaining root ownership for startup's log setup.
        if (!mkdir('/opt/stateful/logs',0755) || !chmod('/opt/stateful/logs',0755))
            throw new RuntimeException('Cannot prepare fixture logs directory');
        function copyGame($s,$d) {
            if (is_link($s)) throw new RuntimeException('Symlink in game seed: '.$s);
            if (is_dir($s)) {
                if (!is_dir($d) && !mkdir($d,0755,true)) throw new RuntimeException($d);
                foreach (array_diff(scandir($s),['.','..']) as $n) copyGame("$s/$n","$d/$n");
            } else {
                if (!copy($s,$d) || !chmod($d,fileperms($s)&0777)) throw new RuntimeException($s);
            }
        }
        mkdir($dst,0755,true);
        foreach (['valheim_server_Data','MonoBleedingEdge','linux64'] as $n)
            if (is_dir("$src/$n")) copyGame("$src/$n","$dst/$n");
        foreach (scandir($src) as $n)
            if (is_file("$src/$n") && preg_match('/^(valheim_server.*|UnityPlayer\.so|lib[^\/]*\.so|steamclient\.so|start_server.*\.sh)$/',$n))
                copyGame("$src/$n","$dst/$n");
        mkdir("$dst/steamapps",0755,true);
        copyGame("$src/steamapps/appmanifest_896660.acf","$dst/steamapps/appmanifest_896660.acf");
        echo file_get_contents("$src/steamapps/appmanifest_896660.acf");
        '''
        self.h.create(helper, self.image, self.volume,
                      ['--network', 'none', '--entrypoint', '/bin/sh', '--mount',
                       f'type=volume,source={self.h.args.game_volume},target=/seed,readonly'],
                      ['-ec', 'php -r "$1" "$2"; chown -R phvalheim:phvalheim /opt/stateful/games',
                       'seed', code, GAME])
        info = self.h.owned(helper)
        source_mount = [m for m in info['Mounts'] if m['Destination'] == '/seed']
        self.h.check(self.phase + ': source volume is read-only before seed starts',
                     len(source_mount) == 1 and not source_mount[0]['RW'])
        docker('start', helper)
        deadline = time.monotonic() + 900
        while time.monotonic() < deadline:
            state = self.h.owned(helper)['State']
            if not state['Running']:
                require(state['ExitCode'] == 0, 'Seed helper failed; see its Docker log')
                break
            time.sleep(3)
        else:
            raise TimeoutError('Seed copy exceeded 900 seconds')
        acf = docker('logs', helper)
        (self.h.out / (self.phase + '-seed-appmanifest.acf')).write_text(acf)
        match = re.search(r'"buildid"\s+"(\d+)"', acf)
        self.h.check(self.phase + ': reproduction seed is Steam build 27032955',
                     match is not None and match[1] == '27032955')

    def boot(self):
        extra = ['--publish', '127.0.0.1::8080', '--publish', '127.0.0.1::8081']
        if self.logs_volume is not None:
            extra += ['--mount',
                      f'type=volume,source={self.logs_volume},target=/opt/stateful/logs,volume-nocopy']
        self.h.create(self.name, self.image, self.volume,
                      extra)
        docker('start', self.name)
        info = self.h.owned(self.name)
        ports = info['NetworkSettings']['Ports']
        for port in ('8080/tcp', '8081/tcp'):
            require(len(ports[port]) == 1 and ports[port][0]['HostIp'] == '127.0.0.1',
                    'Web ports must be dynamic and localhost-only')
        self.url = 'http://127.0.0.1:' + ports['8081/tcp'][0]['HostPort']
        self.meta.update(container=self.name, image=self.image, admin=self.url,
                         workbench=self.url + '/hugins_vibes.php',
                         public='http://127.0.0.1:' + ports['8080/tcp'][0]['HostPort'])
        self.h.save()
        deadline = time.monotonic() + 360
        last = ''
        while time.monotonic() < deadline:
            try:
                settings = self.api('getServerSettings', endpoint='adminAPI.php')['settings']
                ready = self.php('echo is_file("/etc/environment") && '
                                 'preg_match("/^phvalheimVersion=/m",file_get_contents("/etc/environment")) '
                                 '? "ready" : "waiting";')
                if ready == 'ready' and self.sql("SHOW TABLES LIKE 'hv_jobs'") == 'hv_jobs':
                    self.exec('supervisorctl', 'stop', 'phvalheim', user='root')
                    break
            except (RuntimeError, urllib.error.URLError, json.JSONDecodeError, OSError) as exc:
                last = str(exc)
            time.sleep(3)
        else:
            raise TimeoutError('Fixture never became ready: ' + last)
        if int(settings['setupComplete']) != 2:
            self.api('completeSetup', {'basePort': 25000, 'gameDNS': 'fixture.invalid',
                                      'steamAPIKey': '0' * 32}, endpoint='adminAPI.php')
        self.exec('/opt/stateless/engine/tools/pushAnalytics.sh', user='root')
        self.exec('/opt/stateless/engine/tools/pushAnalytics.sh', '--disabled', user='root')
        self.exec('test', '!', '-e', '/opt/stateful/analytics/credential.json', user='root')
        self.h.record(self.name + '-inspection.json', self.h.owned(self.name))
        hashes = self.php(r'''
            $out=[]; foreach (array_merge(glob($argv[1].'/lib/*.php'),
                [$argv[1].'/vibes.php','/opt/stateless/nginx/www/admin/vibesAPI.php',
                 '/opt/stateless/nginx/www/js/vibes.js']) as $f) $out[$f]=hash_file('sha256',$f);
            echo json_encode($out);
        ''', TOOLS)
        self.h.record(self.name + '-shipped-source-hashes.json', json.loads(hashes))

    def empty(self):
        state = self.api('state')
        self.h.record(self.phase + '-initial-state.json', state)
        self.h.check(self.phase + ': no previous Vibes install, jobs, projects, pak or libraries',
                     not state['installed'] and not state['pak']['present']
                     and not state['libs']['present'] and state['projectCount'] == 0
                     and self.sql('SELECT COUNT(*) FROM hv_jobs') == '0'
                     and self.php('echo count(glob("/opt/stateful/vibes/projects/*") ?: []);') == '0'
                     and self.php('echo count(glob("/opt/stateful/vibes/libs/*") ?: []);') == '0'
                     and self.php('echo count(glob("/opt/stateful/vibes/buildpak/*") ?: []);') == '0')

    def inventory(self):
        return json.loads(self.php(r'''
            $base=$argv[1]; $files=[];
            foreach(glob($base.'/valheim_server_Data/Managed/*.dll') as $f)
                $files[basename($f)]=hash_file('sha256',$f);
            preg_match('/"buildid"\s+"(\d+)"/',file_get_contents($base.'/steamapps/appmanifest_896660.acf'),$b);
            preg_match('/"StateFlags"\s+"(\d+)"/',file_get_contents($base.'/steamapps/appmanifest_896660.acf'),$s);
            echo json_encode(['build_id'=>$b[1]??null,'state_flags'=>(int)($s[1]??0),'files'=>$files]);
        ''', GAME))

    def steam(self):
        def validation_failure(result, log, delta):
            if result != '0':
                return 'Steam exited ' + result
            failure = re.search(
                r'timed out|\btimeout\b|bailing|Error!|Missing configuration|'
                r'failed (?:to (?:install|update|validate)|installing)|'
                r'update[^\r\n]*(?:failed|failure)|validation[^\r\n]*(?:failed|failure)',
                log + '\n' + delta, re.I)
            if failure:
                return 'Steam reported failure: ' + failure[0]
            for outcome in re.findall(r'AppID 896660 scheduler finished[^\r\n]*'
                                      r'\(result ([^,\r\n]+)', delta):
                if outcome != 'No Error':
                    return 'Steam scheduler result: ' + outcome
            success = re.search(r"Success! App '896660' fully installed\.", log)
            if not success:
                return 'Steam did not report app 896660 installed'
            # Bootstrap's "Verifying installation" and "Start validating" only
            # announce work; neither proves any game data was actually checked.
            output_validation = re.search(
                r'Update state \(0x[0-9a-f]+\)\s*:\s*validating,\s*progress:\s*100(?:\.0+)?\s',
                log[:success.start()], re.I)
            content_validation = re.search(
                r'AppID 896660 App update changed[^\r\n]*Verifying (?:Installed|Staged),'
                r'.*?Verified [1-9][0-9]*(?:\.[0-9]+)? MB in '
                r'.*?AppID 896660 scheduler finished[^\r\n]*\(result No Error,',
                delta, re.S)
            if not (output_validation or content_validation):
                return 'No fresh completed game-data validation in output/content_log delta'
            return None

        manifest_path = GAME + '/steamapps/appmanifest_896660.acf'
        seed_manifest = self.file(manifest_path)
        self.h.check(self.phase + ': seeded Steam branch is public or unspecified',
                     all(beta.lower() == 'public' for beta in
                         re.findall(r'"betakey"\s+"([^"]*)"', seed_manifest, re.I)))
        self.h.record(self.phase + '-seed-inventory.json', self.inventory())
        self.exec('mkdir', '-p', '/opt/stateful/e2e')
        content_path = GAME + '/Steam/logs/content_log.txt'
        read_content = 'echo json_encode(is_file($argv[1]) ? file_get_contents($argv[1]) : "");'
        # Bootstrap can report exit 0 and success after timing out; retry once.
        for attempt in range(1, 3):
            stem = f'/opt/stateful/e2e/steam-{attempt}'
            artifact = f'{self.phase}-steam-{attempt}'
            before = json.loads(self.php(read_content, content_path))
            (self.h.out / (artifact + '-content-before.log')).write_text(before)
            script = ('timeout --signal=TERM --kill-after=30 "$1" /usr/games/steamcmd '
                      '+@sSteamCmdForcePlatformType linux +force_install_dir "$2" '
                      '+login anonymous +app_update 896660 validate +quit '
                      '>"$3.log" 2>&1; result=$?; printf "%s\\n" "$result" >"$3.exit"')
            docker('exec', '--detach', '--user', 'phvalheim', '--env', 'HOME=' + GAME,
                   self.name, 'sh', '-c', script, 'steam', str(self.h.args.steam_timeout), GAME, stem)
            deadline = time.monotonic() + self.h.args.steam_timeout + 60
            last_note = 0
            while time.monotonic() < deadline:
                result = self.php('echo is_file($argv[1]) ? file_get_contents($argv[1]) : "pending";', stem + '.exit')
                if result != 'pending':
                    break
                if time.monotonic() - last_note > 45:
                    print(self.phase + ': waiting for real Steam stable validation', flush=True)
                    last_note = time.monotonic()
                time.sleep(5)
            else:
                result = 'pending'
            log = self.file(stem + '.log')
            after = json.loads(self.php(read_content, content_path))
            continuous = after.startswith(before)
            delta = after[len(before):] if continuous else ''
            (self.h.out / (artifact + '.log')).write_text(log)
            (self.h.out / (artifact + '-content-after.log')).write_text(after)
            (self.h.out / (artifact + '-content-delta.log')).write_text(delta)
            reason = validation_failure(result, log, delta)
            if not continuous:
                reason = 'content_log rotated/truncated; cannot establish an attempt delta'
            self.h.record(artifact + '.json', {
                'exit_code': int(result) if result != 'pending' else None,
                'accepted': reason is None, 'failure_reason': reason,
                'content_log': content_path, 'content_log_continuous': continuous,
                'content_before_bytes': len(before.encode()),
                'content_after_bytes': len(after.encode()),
                'content_delta_artifact': artifact + '-content-delta.log'})
            if result == 'pending':
                raise TimeoutError('Steam did not write an exit status; inspect retained attempt artifacts')
            if reason is None:
                break
            print(f'{self.phase}: Steam attempt {attempt} rejected: {reason}', flush=True)
        else:
            raise AssertionError('Steam stable validation failed twice; inspect retained logs')
        self.source = self.inventory()
        self.h.record(self.phase + '-current-steam-source.json', self.source)
        self.meta['steam_build_id'] = self.source['build_id']
        manifest = self.file(manifest_path)
        (self.h.out / (self.phase + '-current-steam-appmanifest.acf')).write_text(manifest)
        self.h.check(self.phase + ': validated Steam source remains on the public branch',
                     all(beta.lower() == 'public' for beta in
                         re.findall(r'"betakey"\s+"([^"]*)"', manifest, re.I)))
        completed_builds = re.findall(r'AppID 896660 finished update[^\r\n]*'
                                     r'\(BuildID (\d+)\)', delta)
        self.h.check(self.phase + ': completed Steam update build matches source inventory',
                     not completed_builds or completed_builds[-1] == self.source['build_id'])
        self.h.check(self.phase + ': Steam manifest is fully installed and required files exist',
                     bool(self.source['build_id']) and self.source['state_flags'] & 4 != 0
                     and self.source['state_flags'] & 4011 == 0
                     and all(f in self.source['files'] for f in REQUIRED))
        self.h.check(self.phase + ': both obsolete optional DLLs are absent from current Steam Managed references',
                     all(f not in self.source['files'] for f in OPTIONAL))
        print('STEAM BUILD:', self.source['build_id'], flush=True)

    def configure(self):
        self.api('saveAiProvider', {'kind': 'openai_compatible', 'label': 'E2E precondition only',
                                  'base_url': 'http://127.0.0.1:9/v1', 'api_key': '',
                                  'model': 'synthetic-no-model-turn', 'enabled': True,
                                  'is_default': True}, endpoint='adminAPI.php')
        self.api('saveSettings', {'settings': {'author': {'namespace': 'Issue161', 'display': 'Fixture'},
                 'libs': {'source_world': 'currentstable', 'publicize': True, 'decompile': True},
                 'advanced': {'nuget_online': False, 'allow_prerelease_pak': False}}})
        info = self.api('pakInfo')
        self.h.record(self.phase + '-released-pak.json', info)
        self.h.check(self.phase + ': shipped release resolver selects Build Pak 1.0.0 with checksum',
                     info['version'] == '1.0.0' and bool(info['sha256Url'])
                     and info['url'].startswith('https://github.com/brianmiller/phvalheim-vibes-buildpak/releases/download/'))
        # Independently record the published checksum; installation still downloads/verifies itself.
        expected = self.php('require "' + TOOLS + '/lib/pak.php"; echo vibesPakExpectedSha($argv[1]);',
                            info['sha256Url'])
        self.h.check(self.phase + ': released pak checksum matches issue 161 identity', expected == PAK_SHA)
        self.h.record(self.phase + '-pak-checksum.json', {'sha256': expected, 'url': info['sha256Url']})

    def invalid_source_install(self):
        missing = 'missing-source-' + self.h.run_id
        settings = self.api('settings')['settings']
        source = settings['libs']['source_world']
        before = self.preserved()
        require(source == 'currentstable' and 'assembly_valheim.dll' in self.inventory()['files'],
                'Missing-source probe needs a valid alternative world')
        self.exec('test', '!', '-e', '/opt/stateful/games/valheim/worlds/' + missing)
        state = self.api('state')
        require(not state['installed'] and not state['pak']['present'] and not state['libs']['present']
                and self.sql('SELECT vibesInstalled FROM settings') == '0',
                'Missing-source probe must run before the first real install')
        snapshot = r'''
            $out=[];
            foreach (['buildpak','libs','downloads'] as $dir) {
                $root=$argv[1].'/'.$dir; $out[$dir]=[];
                if (is_dir($root)) foreach (new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f)
                    if ($f->isFile()) $out[$dir][substr($f->getPathname(),strlen($root)+1)]=hash_file('sha256',$f->getPathname());
            }
            echo json_encode($out);
        '''
        files_before = json.loads(self.php(snapshot, VIBES))
        require(not files_before['buildpak'] and not files_before['libs'],
                'Missing-source probe needs empty pak and harvest directories')
        try:
            saved = self.api('saveSettings', {'settings': {'libs': {'source_world': missing}}})
            require(saved['settings']['libs']['source_world'] == missing, 'Missing source was not saved')
            failed, events = self.job('install', {'decompile': True}, expected='failed',
                                      label='configured-source-missing', allow_fast_failure=True)
            require(failed['error'] == f"World '{missing}' is invalid or has no game files to harvest.",
                    'Install did not name the missing configured source: ' + str(failed['error']))
            steps = [event.get('step', '') for event in events]
            require('Checking preconditions' in steps and 'Finding a Build Pak' not in steps,
                    'Invalid configured source was not rejected before pak resolution')
            files_after = json.loads(self.php(snapshot, VIBES))
            self.h.record(self.phase + '-configured-source-missing-files.json',
                          {'before': files_before, 'after': files_after})
            state = self.api('state')
            self.h.check(self.phase + ': invalid configured source leaves installed=0 and no new pak/harvest',
                         self.sql('SELECT vibesInstalled FROM settings') == '0'
                         and not state['installed'] and not state['pak']['present']
                         and not state['libs']['present'] and files_before == files_after)
            self.page('configured-source-missing', installed=False)
        finally:
            self.api('saveSettings', {'settings': {'libs': {'source_world': source}}})
            require(self.preserved() == before, 'Missing-source probe did not restore settings/projects')

    def job(self, kind, payload=None, expected='done', label=None, allow_fast_failure=False):
        label = label or kind
        answer = self.api(kind, {} if payload is None else payload)
        job_id = answer['jobId']
        self.h.record(f'{self.phase}-{label}-enqueue.json', answer)
        deadline = time.monotonic() + self.h.args.job_timeout
        last_note = 0
        observed_uids = set()
        while time.monotonic() < deadline:
            row = self.api('job', id=job_id)['job']
            if row['status'] not in ('running', 'queued'):
                break
            if time.monotonic() - last_note > 45:
                print(f'{self.phase}: job {job_id} {row["step"]} ({row["progress"]}%)', flush=True)
                last_note = time.monotonic()
            if row.get('pid') and row['status'] == 'running':
                uid = self.php('echo posix_getpwnam("phvalheim")["uid"];')
                status = self.php('$p="/proc/".$argv[1]."/status"; echo is_file($p)?file_get_contents($p):"";', str(row['pid']))
                if status:
                    require(re.search(r'^Uid:\s+' + re.escape(uid) + r'\s', status, re.M),
                            'Normal job runner is not running as phvalheim')
                    observed_uids.add(uid)
            time.sleep(4)
        else:
            self.h.record(f'{self.phase}-{label}-timeout.json', self.api('jobLog', id=job_id))
            raise TimeoutError(f'{kind} exceeded {self.h.args.job_timeout}s; fixture retained')
        log = self.api('jobLog', id=job_id)
        log['observed_runtime_uids'] = sorted(observed_uids)
        log['allow_fast_failure'] = allow_fast_failure
        self.h.record(f'{self.phase}-{label}-job.json', log)
        self.h.check(f'{self.phase}: {label} job {job_id} is {expected}: {row.get("error") or ""}',
                     row['status'] == expected and row['finished'] is not None)
        require(self.sql(f'SELECT status FROM hv_jobs WHERE id={int(job_id)}') == expected,
                'DB job status disagrees with HTTP response')
        if expected == 'done':
            require(not row.get('error') and log['events'][-1]['type'] == 'done',
                    'Successful job retained an error or lacks terminal done event')
        if kind == 'install':
            require(observed_uids or (expected == 'failed' and allow_fast_failure),
                    'Did not observe install runner UID; runtime-user proof missing')
        return row, log['events']

    def pak_downloaded(self, events):
        # Consecutive -1 progress updates are suppressed; extraction/selftest need disk proof.
        self.h.check(self.phase + ': normal installer downloaded and checked SHA',
                     any(e.get('step', '').startswith('Downloading Build Pak') for e in events)
                     and any(e.get('step') == 'Verifying the download'
                             and e.get('detail') == 'sha256' for e in events))
        current = VIBES + '/buildpak/current'
        self.exec('test', '-L', current)
        target = self.exec('readlink', '-f', current)
        require(target == VIBES + '/buildpak/1.0.0', 'Current pak does not point to version 1.0.0')
        manifest = json.loads(self.file(current + '/manifest.json'))
        self.h.record(self.phase + '-installed-pak-manifest.json', manifest)
        require(manifest.get('version') == '1.0.0' and manifest.get('arch') == 'x64'
                and manifest.get('selftest') == 'selftest.sh', 'Wrong released pak identity')
        compatible = self.php(PHP_LIB + 'require "' + TOOLS + '/lib/pak.php";'
                              'echo vibesPakCompatible(json_decode(file_get_contents($argv[1]),true))'
                              ' ? "yes" : "no";', current + '/manifest.json')
        require(compatible == 'yes', 'Extracted pak manifest is incompatible with this server')
        bins = manifest['components']['toolBins']
        for binary in ['dotnet/dotnet', 'git/usr/bin/git', bins['ilspycmd'],
                       bins['publicizer'], 'selftest.sh']:
            self.exec('test', '-x', current + '/' + binary)
        # job() checks the expected terminal status, including harvest failure in retry.
        # The installer gates the current swap on selftest; run it independently here too.
        output = self.exec(current + '/selftest.sh', timeout=90)
        (self.h.out / (self.phase + '-pak-selftest.log')).write_text(output + '\n')
        values = dict(line.split('=', 1) for line in output.splitlines() if '=' in line)
        require(values.get('pak') == '1.0.0' and values.get('selftest') == 'ok',
                'Released pak selftest did not report pak=1.0.0 and selftest=ok')
        require(all(values.get(key, '').strip() for key in
                    ['dotnet', 'git', 'ilspycmd', 'publicizer', 'bepinex', 'harmonyx', 'nuget-cache']),
                'Released pak selftest omitted a required component version')
        self.h.check(self.phase + ': extracted compatible pak 1.0.0 passes real selftest as phvalheim', True)

    def harvest_proof(self, label):
        manifest = json.loads(self.file(LIBS + '/manifest.json'))
        self.h.record(f'{self.phase}-{label}-manifest.json', manifest)
        actual = json.loads(self.php(r'''
            $out=[]; foreach (glob($argv[1].'/*.dll') as $f) $out[basename($f)]=hash_file('sha256',$f);
            echo json_encode($out);
        ''', LIBS))
        self.h.record(f'{self.phase}-{label}-library-hashes.json', actual)
        require(manifest['gameBuild'] == self.source['build_id']
                and manifest['sourceWorld'] == 'currentstable', 'Wrong harvest source/build identity')
        require(manifest['assemblySha256'] == self.source['files']['assembly_valheim.dll'],
                'Raw game assembly identity changed during harvest')
        require(set(manifest['files']) == set(actual), 'Manifest and actual harvested DLL set differ')
        require(all(manifest['files'].get(f) == actual[f] for f in actual), 'Harvested hash mismatch')
        require(all(actual.get(f) == self.source['files'][f] for f in REQUIRED), 'Required source DLL hash mismatch')
        for name, sha in actual.items():
            if name != 'assembly_valheim_publicized.dll':
                require(self.source['files'].get(name) == sha, 'Harvest mixed sources: ' + name)
        require(all(f not in actual and f not in manifest['files'] for f in OPTIONAL),
                'Absent optional references survived in harvest/manifest')
        require(manifest['publicized'] is True and manifest['publicizer']
                and actual.get('assembly_valheim_publicized.dll')
                and actual['assembly_valheim_publicized.dll'] != actual['assembly_valheim.dll'],
                'Publicization did not produce a distinct assembly')
        count = int(self.php(r'''
            $n=0; $bytes=0; $root=$argv[1].'/decompiled';
            if(is_dir($root)) foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f)
                if($f->isFile() && $f->getExtension()==='cs' && $f->getSize()>0) $n++;
            echo $n;
        ''', LIBS))
        require(manifest['decompiled'] is True and count > 0 and manifest['typesIndexed'] > 0,
                'Decompile flag/output/type index is missing (nonfatal warnings do not pass)')
        self.h.record(f'{self.phase}-{label}-decompile.json', {'nonempty_cs_files': count,
                      'types_index_sha256': self.php('echo hash_file("sha256",$argv[1]);', LIBS + '/types.txt')})
        self.h.check(self.phase + ': ' + label + ' manifest, source hashes, publicizer and real C# output', True)

    def installed(self, row, label):
        result = row['result']
        require(result['pak'] == '1.0.0' and result['harvested'] is True and result['smoke'] is True
                and result['gameBuild'] == self.source['build_id'], 'Install skipped harvest/smoke')
        require(self.sql('SELECT CONCAT(vibesInstalled, ":", vibesBuildpakVersion) FROM settings') == '1:1.0.0',
                'Installed DB state not committed')
        self.harvest_proof(label)
        smoke = self.file(VIBES + '/logs/smoke-build.log')
        (self.h.out / f'{self.phase}-{label}-smoke-build.log').write_text(smoke)
        diagnostics = json.loads(self.php(PHP_LIB + 'echo json_encode(vibesBuildParseDiagnostics(file_get_contents($argv[1])));',
                                          VIBES + '/logs/smoke-build.log'))
        require(not [d for d in diagnostics if d['severity'] == 'error'] and 'VibesSmoke.dll' in smoke,
                'Smoke build output missing or contains errors')
        self.h.record(f'{self.phase}-{label}-smoke-diagnostics.json',
                      {'diagnostics': diagnostics, 'job_smoke': result['smoke'],
                       'exit_evidence': 'Shipped smokeBuild returns true only for successful process exit and DLL; no numeric exit is persisted'})
        self.page(label, installed=True)

    def page(self, label, installed, project=False):
        state = self.api('state')
        self.h.record(f'{self.phase}-{label}-state.json', state)
        with urllib.request.urlopen(self.url + '/hugins_vibes.php', timeout=30) as response:
            html = response.read().decode()
        (self.h.out / f'{self.phase}-{label}-workbench.html').write_text(html)
        match = re.search(r'<script\b[^>]*\bid="vbInitial"[^>]*>(.*?)</script>', html, re.S)
        require(match is not None, 'Served UI has no initial state')
        initial = json.loads(match[1])
        require(initial['installed'] == state['installed'] == installed, 'UI bootstrap/API installed state disagrees')
        require(not state['jobs'], 'Terminal page still has an open job')
        if installed:
            require(state['pakReady'] and state['libs']['present'] and state['runner']['ok']
                    and state['lastJob']['status'] == 'done' and not state['lastJob']['error'],
                    'Failed-install state not cleared')
            require('id="vbBtnBuild"' in html and 'id="vbBtnPackage"' in html, 'Workbench scaffolding missing')
            require(initial['libs']['present'] and initial['projectCount'] == state['projectCount'],
                    'UI bootstrap has stale workshop state')
            if project:
                require(state['projectCount'] > 0, 'Workbench has no project')
        else:
            require(state['lastJob']['status'] == 'failed' and state['lastJob']['error'],
                    'Failed install not visible through state API')
        self.h.record(f'{self.phase}-{label}-ui-review.json',
                      {'bootstrap': initial, 'expected_router_stage':
                       ('working' if project else 'empty') if installed else 'intro',
                       'rendered_browser': 'pending; use retained workbench URL'})
        require(self.sql("SELECT COUNT(*) FROM hv_jobs WHERE kind='turn'") == '0'
                and self.sql('SELECT COUNT(*) FROM hv_sessions') == '0',
                'Install validation must never create an AI turn/session')

    def project(self):
        row = self.api('createProject', {'name': 'CurrentGameProbe', 'namespace': 'Issue161',
                       'description': 'Current stable installation regression', 'template': 'basic-plugin'})['project']
        self.h.record(self.phase + '-project-created.json', row)
        self.project_id = row['id']
        self.project_dir = row['dir']
        require(row['template'] == 'basic-plugin' and row['exists'], 'Template project not created')
        self.build_package('initial')

    def build_package(self, label):
        self.job('build', {'id': self.project_id, 'configuration': 'Release'}, label=label + '-build')
        project = self.api('project', id=self.project_id)['project']
        self.h.record(f'{self.phase}-{label}-project.json', project)
        require(project['last_build_ok'] == 1 and project['lastBuild']['ok'] is True
                and project['lastBuild']['errors'] == [], 'Project build diagnostics are not green')
        (self.h.out / f'{self.phase}-{label}-project-build.log').write_text(
            self.file(self.project_dir + '/' + project['lastBuild']['log']))
        packaged, _ = self.job('package', {'id': self.project_id}, label=label + '-package')
        name = packaged['result']['zip']
        query = urllib.parse.urlencode({'action': 'downloadPackage', 'id': self.project_id, 'file': name})
        with urllib.request.urlopen(self.url + '/vibesAPI.php?' + query, timeout=30) as response:
            data = response.read()
        allowed = ['CHANGELOG.md', 'README.md', 'icon.png', 'manifest.json', 'plugins/CurrentGameProbe.dll']
        with zipfile.ZipFile(io.BytesIO(data)) as archive:
            require(sorted(archive.namelist()) == sorted(allowed), 'ZIP must contain exactly allowed entries')
            require(archive.testzip() is None and all(z.file_size > 0 for z in archive.infolist()),
                    'Corrupt or empty package entry')
            manifest = json.loads(archive.read('manifest.json'))
            require(manifest['name'] == 'CurrentGameProbe' and manifest['version_number'] == '0.1.0',
                    'Package manifest identity differs from template project')
            dll = archive.read('plugins/CurrentGameProbe.dll')
            require(dll[:2] == b'MZ', 'Packaged plugin is not a PE assembly')
            require(hashlib.sha256(dll).hexdigest() == self.php('echo hash_file("sha256",$argv[1]);',
                    self.project_dir + '/bin/Release/net472/CurrentGameProbe.dll'), 'Package contains stale DLL')
        # Save only after proving this ZIP contains no game/framework references.
        (self.h.out / f'{self.phase}-{label}-{name}').write_bytes(data)
        self.h.check(self.phase + ': ' + label + ' normal build/package, exact ZIP and no reference DLLs', True)
        self.page(label + '-project', installed=True, project=True)

    def preserved(self):
        return json.loads(self.php(PHP_LIB + r'''
            $files=[]; $root=vibesProjectsDir();
            if(is_dir($root)) foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $f)
                if($f->isFile()) $files[substr($f->getPathname(),strlen($root)+1)]=hash_file('sha256',$f->getPathname());
            ksort($files);
            echo json_encode(['files'=>$files,
              'settings_sha256'=>hash('sha256',(string)$pdo->query('SELECT vibesSettings FROM settings LIMIT 1')->fetchColumn()),
              'projects'=>$pdo->query('SELECT * FROM hv_projects ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)]);
        '''))

    def hide_required(self):
        path = MANAGED + '/' + MISSING
        self.exec('test', '-f', path)
        self.exec('test', '!', '-e', path + '.e2e-held')
        self.exec('mv', path, path + '.e2e-held')

    def restore_required(self):
        path = MANAGED + '/' + MISSING
        self.exec('test', '!', '-e', path)
        self.exec('mv', path + '.e2e-held', path)
        require(self.inventory() == self.source, 'Game source changed beyond reversible required-file probe')

    def missing_failure(self, row):
        error = row['error'] or ''
        require(MISSING in error and all(f not in error for f in OPTIONAL),
                'Required-file failure was missing or incorrectly blamed optional DLLs: ' + error)
        require(self.php('echo is_file($argv[1]) ? "present" : "absent";', LIBS + '/manifest.json') == 'absent',
                'Failed harvest left a success manifest')
        require('assembly_valheim.dll' in self.inventory()['files'], 'Positive game source control missing')

    def reharvest(self):
        before = self.preserved()
        require(before['files'] and before['projects'], 'Preservation test needs an existing project')
        self.h.record(self.phase + '-before-reharvest-preservation.json', before)
        self.hide_required()
        try:
            failed, _ = self.job('harvest', {'world': 'currentstable'}, expected='failed', label='required-missing')
            self.missing_failure(failed)
        finally:
            self.restore_required()
        # Simulate stale optional references left by an older workshop, only in fixture libs.
        self.php('foreach(array_slice($argv,1) as $f) { if(file_exists($f)) exit(2); '
                 'if(file_put_contents($f,"synthetic stale optional reference\\n")===false) exit(3); }',
                 *[LIBS + '/' + f for f in OPTIONAL])
        self.job('harvest', {'world': 'currentstable'}, label='existing-workshop-reharvest')
        self.harvest_proof('reharvest')
        after = self.preserved()
        self.h.record(self.phase + '-after-reharvest-preservation.json', after)
        self.h.check(self.phase + ': failed and successful re-harvest preserve all project/settings hashes', before == after)
        self.build_package('after-reharvest')


def clean(h):
    f = Fixture(h, 'clean', h.args.image)
    f.seed()
    f.boot()
    f.empty()
    f.steam()
    f.configure()
    f.invalid_source_install()
    installed, events = f.job('install', {'decompile': True})
    f.pak_downloaded(events)
    f.installed(installed, 'clean-install')
    f.project()
    f.reharvest()


def retry(h):
    f = Fixture(h, 'retry', h.args.baseline or h.args.image)
    f.seed()
    f.boot()
    f.empty()
    f.steam()
    f.configure()
    if not h.args.baseline:
        f.invalid_source_install()
    before = f.preserved()
    if h.args.baseline:
        failed, events = f.job('install', {'decompile': True}, expected='failed', label='original-bug')
        expected = ("World 'currentstable' is missing reference assemblies: System.Memory.dll, "
                    'System.Runtime.CompilerServices.Unsafe.dll. Update the world and harvest again.')
        h.check('retry: original image reproduces exact two-DLL error', failed['error'] == expected)
    else:
        f.hide_required()
        try:
            failed, events = f.job('install', {'decompile': True}, expected='failed', label='failed-install')
            f.missing_failure(failed)
        finally:
            f.restore_required()
        h.evidence['limitations'].append('Original two-DLL failure not exercised; set PHV_VIBES_BASELINE_IMAGE')
    f.pak_downloaded(events)
    require(f.sql('SELECT vibesInstalled FROM settings') == '0', 'Failed install marked installed')
    f.page('failed-install', installed=False)
    require(f.preserved() == before, 'Failed install changed project/settings snapshot')
    if h.args.baseline:
        original = f.name
        h.stop(original)
        f.name = f.prefix + '-candidate'
        f.image = h.args.image
        f.meta['baseline_container'] = original
        f.boot()
        require(f.inventory() == f.source, 'Candidate recreation changed source game files')
        require(f.preserved() == before, 'Candidate recreation changed projects/settings')
        require(f.api('state')['lastJob']['id'] == failed['id'], 'Recreation lost the original failed job')
    installed, _ = f.job('install', {'decompile': True}, label='retry-install')
    require(f.preserved() == before, 'Retry changed project/settings snapshot')
    f.installed(installed, 'retry-install')
    f.project()
    f.reharvest()


def main():
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument('--phase', choices=['all', 'clean', 'retry'], default='all')
    parser.add_argument('--artifacts-dir', type=Path, default=ROOT)
    parser.add_argument('--data-dir', type=Path,
                        help='existing parent for new bind-backed fixture volumes (default: Docker storage)')
    parser.add_argument('--job-timeout', type=int, default=14400)
    parser.add_argument('--steam-timeout', type=int, default=2400)
    args = parser.parse_args()
    args.image = os.environ.get('PHV_VIBES_TEST_IMAGE', '')
    args.baseline = os.environ.get('PHV_VIBES_BASELINE_IMAGE', '')
    args.game_volume = os.environ.get('PHV_VIBES_GAME_VOLUME', 'phv-vibes-current-game-e2e-data')
    args.keep = os.environ.get('PHV_VIBES_TEST_KEEP') == '1'
    require(args.job_timeout >= 7200 and args.steam_timeout >= 600, 'Timeouts too short for real toolchain/game validation')
    require(args.artifacts_dir.is_dir(), 'Artifact parent must already exist on the large workspace disk')
    require(args.data_dir is None or args.data_dir.is_dir(),
            'Data parent must already exist on the large workspace disk')
    require(re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]+', args.game_volume), 'Use a named source volume, not a host path')
    require(not args.baseline or args.baseline == BASELINE, 'Baseline must be the exact issue 161 reproduction digest')
    require(not args.baseline or args.phase != 'clean', 'Baseline is only used by retry/all phases')
    identity = image_identity(args.image)
    baseline_identity = image_identity(args.baseline) if args.baseline else None
    docker('volume', 'inspect', args.game_volume)
    h = Harness(args)
    h.evidence.update(image=identity, baseline_image=baseline_identity,
                      checkout_revision=run(['git', '-C', str(ROOT), 'rev-parse', 'HEAD']).stdout.strip(),
                      checkout_status=run(['git', '-C', str(ROOT), 'status', '--short']).stdout.strip(),
                      checkout_note='Context only: exact-image code hashes are captured inside each fixture')
    h.save()
    code = 1
    try:
        if args.phase in ('all', 'clean'):
            clean(h)
        if args.phase in ('all', 'retry'):
            retry(h)
        h.evidence['status'] = 'passed'
        code = 0
    except BaseException as exc:
        h.evidence.update(status='failed', error=str(exc))
        (h.out / 'failure.txt').write_text(traceback.format_exc())
        print('FAIL:', exc, file=sys.stderr, flush=True)
    finally:
        try:
            h.finish()
        except Exception as exc:
            h.evidence.update(status='failed', cleanup_error=str(exc))
            h.save()
            print('FAIL:', exc, file=sys.stderr, flush=True)
            code = 1
    return code


if __name__ == '__main__':
    sys.exit(main())
