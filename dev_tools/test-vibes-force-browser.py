#!/usr/bin/env python3
# requires: manual
"""Run once on fresh fixture_presentation.py output via PHV_PRESENTATION_FIXTURE.

Downloads the released Build Pak twice. Leaves the disposable fixture's engine stopped.
"""
import json
import os
import re
import subprocess
import time
from pathlib import Path

from playwright.sync_api import TimeoutError as PlaywrightTimeout
from playwright.sync_api import expect, sync_playwright

from fixture_analytics import assert_isolated


REPO = 'brianmiller/phvalheim-vibes-buildpak'
CURRENT = '/opt/stateful/vibes/buildpak/current'
JOB_TIMEOUT = 900


def require(condition, message):
    if not condition:
        raise SystemExit('FAIL: ' + message)


def docker(*args, timeout=30):
    result = subprocess.run(['docker', *args], capture_output=True, text=True, timeout=timeout)
    require(result.returncode == 0, f'fixture docker {args[0]} failed (exit {result.returncode})')
    return result.stdout.strip()


def fixture():
    path = os.environ.get('PHV_PRESENTATION_FIXTURE')
    require(path, 'set PHV_PRESENTATION_FIXTURE to fresh fixture_presentation.py output')
    data = json.loads(Path(path).read_text())
    name = data['name']
    require(re.fullmatch(r'phv-presentation-[0-9a-f]{8}', name), 'refusing non-presentation container')
    info = json.loads(docker('inspect', '--type', 'container', name))[0]
    assert_isolated(info)
    require(info['Name'] == '/' + name and info['State']['Running'], 'fixture is not running')
    volumes = [m.get('Name') for m in info['Mounts'] if m['Destination'] == '/opt/stateful']
    require(volumes == [name + '-data'] and data['volume'] == name + '-data', 'unexpected fixture data volume')
    binding, = info['NetworkSettings']['Ports']['8081/tcp']
    admin = 'http://127.0.0.1:' + binding['HostPort']
    require(binding['HostIp'] == '127.0.0.1' and data['admin'] == admin, 'unexpected fixture admin URL')
    return info['Id'], admin


def sql(container, query):
    return docker('exec', '-u', 'root', container, 'mysql', '-NBr', '-uroot', 'phvalheim', '-e', query)


def api(page, admin, action, data=None):
    url = admin + '/vibesAPI.php?action=' + action
    response = page.request.get(url) if data is None else page.request.post(url, data=data)
    body = response.json()
    require(response.ok and body.get('success'), f'{action} failed (HTTP {response.status})')
    return body


def check_job(container, job_id, version, forced):
    row = sql(container, f"""SELECT status, progress, args, result FROM hv_jobs
        WHERE id={int(job_id)} AND kind='pak-update' AND project_id IS NULL
        AND session_id IS NULL AND finished IS NOT NULL AND error IS NULL""")
    require(row, 'missing completed server-wide Build Pak job')
    status, progress, args, result = row.split('\t')
    require(status == 'done' and progress == '100', 'Build Pak job did not finish successfully')
    require(json.loads(args)['force'] is forced, 'wrong force flag in hv_jobs')
    result = json.loads(result)
    require(result['updated'] is True and result['pak'] == version, 'wrong installed release')
    if forced:
        require(result['previous'] == version and result['forced'] is True, 'expected same-version reinstall')


def failed_job(job):
    error = job.get('error') or ''
    if 'rate limit' in error:
        raise SystemExit('FAIL: GitHub API rate limit reached during Build Pak lookup')
    if re.search(r'releases|download failed|sha256 asset|no build pak release', error, re.I):
        raise SystemExit('FAIL: GitHub release or asset unavailable. Check outbound network and rate limits.')
    raise SystemExit(f"FAIL: Build Pak job {job['id']} ended as {job['status']}")


def prepare(page, container, admin):
    state = api(page, admin, 'state')
    require(not state['installed'] and not state['pak']['present'] and not state['libs']['present']
            and not state['ai'].get('id') and not state['worldsWithServerFiles']
            and not state['projectCount'] and not state['jobs'],
            'requires a fresh fixture without games, libraries, providers or projects')
    docker('exec', container, 'sh', '-ec',
           'supervisorctl stop phvalheim || supervisorctl status phvalheim | grep -q STOPPED')
    sql(container, 'UPDATE settings SET vibesInstalled=1, vibesNoticeShown=1')
    saved = api(page, admin, 'saveSettings', {'settings': {
        'defaults': {'provider_id': None},
        'buildpak': {'repo': REPO, 'channel': 'stable', 'override_url': ''},
        'advanced': {'allow_prerelease_pak': False}}})
    pak = saved['settings']['buildpak']
    require(pak['repo'] == REPO and not pak['override_url'], 'unexpected Build Pak source')
    job_id = api(page, admin, 'pakUpdate', {})['jobId']
    deadline = time.monotonic() + JOB_TIMEOUT
    while time.monotonic() < deadline:
        job = api(page, admin, f'job&id={job_id}')['job']
        if job['status'] not in ('queued', 'running'):
            break
        time.sleep(1)
    else:
        raise SystemExit('FAIL: initial Build Pak job timed out. Check GitHub release asset access.')
    if job['status'] != 'done':
        failed_job(job)
    version = job['result']['pak']
    require(re.fullmatch(r'[A-Za-z0-9_-][A-Za-z0-9._-]{0,31}', version), 'invalid release version')
    check_job(container, job_id, version, False)
    print(f'GitHub Build Pak {version} normal job {job_id} done', flush=True)
    return version


def open_settings(page, version):
    expect(page.locator('body')).to_have_attribute('data-vb-ready', '1')
    page.locator('#vbBtnSettings').click()
    page.locator('#vbSettingsNav [data-stab="dev"]').click()
    expect(page.locator('#vbSetPak .v').first).to_have_text(version)
    expect(page.locator('#vbSetPakUpdate')).to_be_hidden()
    force = page.locator('#vbSetPakRedownload')
    expect(force).to_have_text('Force update Build Pak')
    return force


def watch_streams(page, admin):
    # Observe the page's own EventSource connections without opening a second reader.
    session = page.context.new_cdp_session(page)
    streams = {}

    def response(event):
        r = event['response']
        if r['url'].startswith(admin + '/vibesStream.php?job=') and r['mimeType'] == 'text/event-stream':
            streams[event['requestId']] = (r['url'], [])

    def message(event):
        if event['requestId'] in streams:
            streams[event['requestId']][1].append(json.loads(event['data']))

    session.on('Network.responseReceived', response)
    session.on('Network.eventSourceMessageReceived', message)
    session.send('Network.enable')
    return streams


def exercise(page, admin, version):
    page.goto(admin + '/hugins_vibes.php')
    force = open_settings(page, version)
    streams = watch_streams(page, admin)
    with page.expect_response(admin + '/vibesAPI.php?action=pakUpdate') as submitted:
        force.click()
    response = submitted.value
    require(response.ok and response.request.method == 'POST'
            and response.request.post_data_json.get('force') is True, 'force button failed to POST force=true')
    job_id = response.json()['jobId']
    stream_url = admin + f'/vibesStream.php?job={job_id}&after=0'
    expect(force).to_be_disabled()
    expect(page.locator('#vbSetPakUpdate')).to_be_disabled()
    progress = page.locator('#vbSetPakProgress')
    expect(progress.get_by_role('progressbar')).to_be_visible()
    sample = page.wait_for_function("""() => {
        const root = document.querySelector('#vbSetPakProgress');
        const bar = root.querySelector('[role=progressbar]');
        const text = root.querySelector('[role=status]').innerText;
        const pct = Number(bar.getAttribute('aria-valuenow'));
        if (bar.hidden) return {ended: true};
        if (text.includes('Downloading Build Pak') && pct > 0 && pct < 100)
            return {text, pct, width: bar.firstElementChild.style.width};
    }""", timeout=150000).json_value()
    if sample.get('ended'):
        job = api(page, admin, f'job&id={job_id}')['job']
        require(job['status'] != 'done', 'force finished without visible intermediate download progress')
        failed_job(job)
    pct = sample['pct']
    frames = [e for url, events in streams.values() if url == stream_url for e in events]
    require(sample['width'] == f'{pct}%' and sample['text'].endswith(f'{pct}%')
            and any(e['type'] == 'status' and e['progress'] == pct and ' of ' in e.get('detail', '')
                    and e['detail'] in sample['text'] for e in frames), 'UI progress does not match download SSE')

    streams.clear()
    with page.expect_response(stream_url):
        page.reload(wait_until='domcontentloaded')
    banner = page.locator('#vbPakProgress')
    expect(banner.get_by_role('progressbar')).to_be_visible()
    expect(page.locator('#vbPakClose')).to_be_hidden()
    force = open_settings(page, version)
    expect(force).to_be_disabled()
    expect(progress.get_by_role('progressbar')).to_be_visible()
    status = progress.get_by_role('status')
    expect(status).to_contain_text(re.compile('Complete|Failed|Already up to date'), timeout=JOB_TIMEOUT * 1000)
    if 'Failed' in status.inner_text():
        failed_job(api(page, admin, f'job&id={job_id}')['job'])
    success = f'Build Pak update · Complete · Build Pak {version}'
    expect(status).to_have_text(success)
    expect(progress.get_by_role('progressbar')).to_be_hidden()
    expect(force).to_be_enabled()
    expect(page.locator('#vbSetPakUpdate')).to_be_enabled()
    check = page.locator('#vbSetPakCheck')
    try:
        with page.expect_response(admin + '/vibesAPI.php?action=pakInfo&force=1', timeout=60000) as lookup:
            check.click(timeout=5000)
        info = lookup.value.json()
    except (PlaywrightTimeout, ValueError):
        raise SystemExit('FAIL: Check for updates did not return GitHub release data. Check network access.') from None
    require(info.get('success'), 'GitHub Build Pak lookup failed. Check outbound network and rate limits.')
    require(info['url'].startswith(f'https://github.com/{REPO}/releases/download/')
            and info['sha256Url'] and not info['prerelease'] and info['version'] == version,
            'expected the current stable GitHub release with checksum')
    expect(check).to_be_enabled()
    expect(force).to_be_enabled()
    page.locator('#vbSettings [data-close]').first.click()
    expect(banner.get_by_role('status')).to_have_text(success)
    expect(banner.get_by_role('progressbar')).to_be_hidden()
    page.locator('#vbPakClose').click()
    expect(page.locator('#vbPakBanner')).to_be_hidden()

    resumed = [e for url, events in streams.values() if url == stream_url for e in events]
    require(any(e.get('step') == 'Checking the toolchain' for e in resumed)
            and any(e['type'] == 'done' or (e['type'] == 'job' and e['status'] == 'done') for e in resumed),
            'resumed stream missing toolchain check or completion')
    print(f'Force job {job_id} matched UI at {pct}%, reloaded, {len(resumed)} SSE frames, controls restored')
    return job_id


def current_identity(container, version):
    require(docker('exec', container, 'readlink', CURRENT) == version, 'unexpected current Build Pak target')
    return docker('exec', container, 'stat', '-Lc', '%d:%i', CURRENT)


def main():
    container, admin = fixture()
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        page = browser.new_page(viewport={'width': 1440, 'height': 1000})
        errors = []
        page.on('pageerror', lambda error: errors.append(error.name))
        version = prepare(page, container, admin)
        before = current_identity(container, version)
        job_id = exercise(page, admin, version)
        check_job(container, job_id, version, True)
        after = current_identity(container, version)
        require(before != after, 'current Build Pak directory was reused')
        state = api(page, admin, 'state')
        require(state['installed'] and state['pakReady'] and state['pak']['version'] == version
                and not state['libs']['present'] and not state['worldsWithServerFiles'] and not state['jobs'],
                'expected only the released Build Pak with no libraries, games or pending jobs')
        require(sql(container, 'SELECT COUNT(*) FROM hv_projects') == '0', 'unexpected Vibes project')
        require(sql(container, 'SELECT COUNT(*) FROM hv_jobs') == '2', 'unexpected additional job')
        require(sql(container, 'SELECT vibesBuildpakVersion FROM settings') == version, 'wrong saved version')
        output = docker('exec', '-u', 'phvalheim', container, CURRENT + '/selftest.sh', timeout=90)
        values = dict(line.split('=', 1) for line in output.splitlines() if '=' in line)
        require(values.get('selftest') == 'ok' and values.get('pak') == version, 'fresh selftest failed')
        require(not errors, f'{len(errors)} uncaught browser errors')
        browser.close()
        print(f'PASS Build Pak {version} forced job {job_id} done, SSE resumed, directory replaced, '
              'no project, selftest OK')


if __name__ == '__main__':
    main()
