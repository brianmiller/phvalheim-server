#!/usr/bin/env python3
# requires: manual
"""#170. Run with PHV_PRESENTATION_FIXTURE from fixture_presentation.py and Chromium."""

import inspect
import json
import os
import re
import select
import subprocess
from contextlib import contextmanager
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

from fixture_analytics import assert_isolated


def presentation_fixture():
    fixture = json.loads(Path(os.environ['PHV_PRESENTATION_FIXTURE']).read_text())
    name = fixture['name']
    if not re.fullmatch(r'phv-presentation-[0-9a-f]{8}', name):
        raise RuntimeError('Expected a named presentation fixture')
    info, = json.loads(subprocess.check_output(['docker', 'inspect', name], timeout=10))
    assert_isolated(info)
    data, = [m for m in info['Mounts'] if m['Destination'] == '/opt/stateful']
    port, = info['NetworkSettings']['Ports']['8081/tcp']
    if (info['Name'] != '/' + name or data.get('Name') != name + '-data'
            or data['Name'] != fixture['volume'] or port['HostIp'] != '127.0.0.1'
            or fixture['admin'] != 'http://127.0.0.1:' + port['HostPort']):
        raise RuntimeError('Presentation container, volume or admin URL mismatch')
    return info['Id'], fixture['admin']


def seed():
    import modConfigs as mc
    from pathlib import Path

    providers = mc.rows("SELECT id, label, model FROM ai_providers")
    if len(providers) > 1 or any(row[1:] != ['Config fixture', 'config-test'] for row in providers):
        raise RuntimeError('Use a fresh presentation fixture without other providers')

    wid = mc.world_id('Ravenholm')
    mc.sql(f"""
        INSERT INTO mods (source,owner,name,full_name,latest_version)
        VALUES ('vibes','Fixture','RavenClock','Fixture-RavenClock','1.0.0')
        ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id);
        SET @mid=LAST_INSERT_ID();
        INSERT INTO world_mods (world_id,mod_id,is_dep) VALUES ({wid},@mid,0)
        ON DUPLICATE KEY UPDATE is_dep=0;
        INSERT INTO mod_plugin_guids (mod_id,guid,plugin_name,learned,manual)
        VALUES (@mid,'fixture.ravenclock','RavenClock',1,0)
        ON DUPLICATE KEY UPDATE learned=1;
    """)
    mid, = mc.rows("SELECT id FROM mods WHERE source='vibes' AND owner='Fixture' AND name='RavenClock'")
    folder = Path(mc.server_config_dir('Ravenholm'))
    folder.mkdir(parents=True, exist_ok=True)
    cfg = folder / 'fixture.ravenclock.cfg'
    if not cfg.exists():
        cfg.write_text("""## Settings file was created by plugin RavenClock v1.0.0
## Plugin GUID: fixture.ravenclock

[Timing]

## Interval in seconds.
# Setting type: Int32
# Default value: 30
# Acceptable value range: From 1 to 60
Interval = 17
""")
    log = Path('/opt/stateful/logs/valheimworld_Ravenholm.log')
    marker = '[Warning: RavenClock] Tick drift detected in the clock loop'
    if not log.exists() or marker not in log.read_text():
        with log.open('a') as stream:
            stream.write(marker + '\n')
    return wid, mid[0], int(providers[0][0]) if providers else 0


def overrides(wid):
    import modConfigs as mc

    return mc.rows(f"""SELECT cfg_file, section, ckey, cvalue, mod_id, server_only, overridable
                       FROM mod_config_overrides WHERE world_id={wid}""")


def in_fixture(container, function, *args):
    code = ('import json, sys\nsys.path.insert(0, "/opt/stateless/engine/tools")\n'
            + inspect.getsource(function) + f'\nprint(json.dumps({function.__name__}(*{args!r})))')
    return json.loads(subprocess.check_output(
        ['docker', 'exec', container, 'python3', '-c', code], timeout=15))


def serve(mid, saved, target):
    import json
    import select
    import signal
    import sys
    from http.server import BaseHTTPRequestHandler, HTTPServer

    setting = dict(world='Ravenholm', file='fixture.ravenclock.cfg', section='Timing', key='Interval')
    calls = [
        ('search_log', dict(file='valheimworld_Ravenholm.log', pattern='RavenClock')),
        ('list_mod_configs', dict(world='Ravenholm', query='RavenClock')),
        ('read_mod_config', setting),
        ('set_mod_config', dict(setting, value=target)),
    ]

    def reply(request):
        assert request['model'] == 'config-test' and request['stream']
        offered = {tool['function']['name'] for tool in request['tools']}
        results = [m for m in request['messages'] if m['role'] == 'tool']
        assert [m['tool_call_id'] for m in results] == [name for name, _ in calls[:len(results)]]
        if results:
            last = results[-1]['content']
            if len(results) == 1:
                assert 'Tick drift detected in the clock loop' in last
            elif len(results) in (2, 3):
                data = json.loads(last)
                assert data['world'] == 'Ravenholm'
                entry, = data['entries']
                assert entry['mod_id'] == int(mid)
                assert all(entry[k] == setting[k] for k in ('file', 'section', 'key'))
                if len(results) == 3:
                    assert entry['type'] == 'Int32' and entry['range'] == ['1', '60']
                    assert entry['disk'] == '17' and entry['saved'] == saved
                    assert entry['effective'] == (saved or '17')
            else:
                result = json.loads(last)
                assert result['proposed'] is True and result['done'] is False
                return {'content': 'RavenClock change ready for review.'}
        name, args = calls[len(results)]
        assert name in offered, name
        return {'tool_calls': [{'index': 0, 'id': name, 'type': 'function',
                                'function': {'name': name, 'arguments': json.dumps(args)}}]}

    class Provider(BaseHTTPRequestHandler):
        def do_GET(self):
            assert self.path == '/v1/models'
            self.send_response(200)
            self.send_header('Content-Type', 'application/json')
            self.end_headers()
            self.wfile.write(b'{"data":[{"id":"config-test","context_length":64000}]}')

        def do_POST(self):
            assert self.path == '/v1/chat/completions'
            delta = reply(json.loads(self.rfile.read(int(self.headers['Content-Length']))))
            self.send_response(200)
            self.send_header('Content-Type', 'text/event-stream')
            self.end_headers()
            event = json.dumps({'choices': [{'delta': delta}]})
            self.wfile.write(f'data: {event}\n\ndata: [DONE]\n\n'.encode())

    signal.alarm(90)
    with HTTPServer(('127.0.0.1', 0), Provider) as server:
        print(server.server_port, flush=True)
        while sys.stdin not in select.select([sys.stdin, server], [], [])[0]:
            server.handle_request()


@contextmanager
def provider(container, *args):
    code = inspect.getsource(serve) + f'\nserve(*{args!r})'
    with subprocess.Popen(['docker', 'exec', '-i', container, 'python3', '-c', code],
                          stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True) as proc:
        try:
            if not select.select([proc.stdout], [], [], 10)[0]:
                raise TimeoutError('Fixture provider failed to start')
            yield f'http://127.0.0.1:{int(proc.stdout.readline())}/v1'
        finally:
            proc.stdin.close()
            proc.wait(timeout=10)


def main():
    container, admin = presentation_fixture()
    wid, mid, pid = in_fixture(container, seed)
    before = in_fixture(container, overrides, wid)
    identity = ['fixture.ravenclock.cfg', 'Timing', 'Interval']
    saved = before[0][3] if before else None
    if before and (saved not in ('24', '36') or before != [identity + [saved, mid, '1', '0']]):
        raise RuntimeError('Unexpected Ravenholm overrides. Use a fresh presentation fixture.')
    # Alternate on reruns so the saved value can differ from the disk value.
    target = '36' if saved == '24' else '24'
    with provider(container, mid, saved, target) as url, sync_playwright() as pw:
        browser = pw.chromium.launch()
        page = browser.new_page(viewport={'width': 1440, 'height': 1000})
        errors = []
        page.on('pageerror', lambda error: errors.append(str(error)))
        api = admin + '/adminAPI.php?action='
        result = page.request.post(api + 'saveAiProvider', data={
            'id': pid, 'kind': 'openai_compatible', 'label': 'Config fixture',
            'base_url': url, 'model': 'config-test', 'enabled': 1,
        }).json()
        assert result['success'], result
        editor = page.request.get(api + 'getModConfigs&world=Ravenholm').json()
        config, = [f for f in editor['files'] if f['file'] == identity[0]]
        assert config['mod_id'] == int(mid) and not config['remembered']
        entry, = config['entries']
        assert entry['type'] == 'Int32' and entry['file_value'] == '17'
        assert entry['value'] == (saved or '17')

        page.goto(admin + '/index.php', wait_until='domcontentloaded')
        page.locator('#aiHelperBtn').click()
        expect(page.locator('#aiModelBtnLabel')).to_contain_text('config-test')
        page.locator('#aiWorldSelect').select_option('Ravenholm')
        page.locator('#aiInput').fill(
            f'Investigate the RavenClock warning in the log and propose an interval of {target} seconds.')
        page.locator('#aiSendBtn').click()
        expect(page.locator('#aiMessages')).to_contain_text(
            'RavenClock change ready for review.', timeout=30000)
        card = page.locator('#aiMessages .ai-proposal')
        expect(card).to_be_visible()
        expect(card.locator('.ai-proposal-body')).to_contain_text(
            f"Ravenholm / Fixture-RavenClock / {identity[0]} [Timing] Interval {saved or '17'} → {target}.")
        assert in_fixture(container, overrides, wid) == before, 'Override changed before Apply'
        card.get_by_role('button', name='Apply', exact=True).click()
        expect(card.locator('.ai-proposal-note')).to_contain_text('Saved one override.')
        assert in_fixture(container, overrides, wid) == [identity + [target, mid, '1', '0']]
        assert not errors, errors
        browser.close()
    print('Hugin log search, config inspection, confirmation and persistence passed')


if __name__ == '__main__':
    main()
