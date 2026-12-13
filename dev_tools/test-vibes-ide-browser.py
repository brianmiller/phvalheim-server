#!/usr/bin/env python3
# requires: manual
"""Exercise #176 on fresh fixture_presentation.py output via PHV_PRESENTATION_FIXTURE.

The fixture uses local Linux Git and a disabled dotnet placeholder when the
Build Pak is absent. Repeat runs add a new template project. Set
PHV_IDE_SCREENSHOTS to a directory to capture the desktop and narrow layouts.
"""
import json
import os
import re
import subprocess
import uuid
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

from fixture_analytics import assert_isolated


PLUGIN = 'src/Plugin.cs'
README = 'README.md'
ANSWER = 'Summary of the earlier work.'
DESKTOP = {'width': 1680, 'height': 1050}


def require(condition, message):
    if not condition:
        raise SystemExit('FAIL: ' + message)


def docker(*args):
    result = subprocess.run(['docker', *args], capture_output=True, text=True, timeout=20)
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
    require(all(not m['RW'] or m['Destination'] == '/opt/stateful' for m in info['Mounts']),
            'unexpected writable fixture mount')
    binding, = info['NetworkSettings']['Ports']['8081/tcp']
    admin = 'http://127.0.0.1:' + binding['HostPort']
    require(binding['HostIp'] == '127.0.0.1' and data['admin'] == admin, 'unexpected fixture admin URL')
    return info['Id'], admin


def api(page, admin, action, data=None):
    url = admin + '/vibesAPI.php?action=' + action
    response = page.request.fetch(url, method='GET' if data is None else 'POST', data=data,
                                  max_redirects=0, timeout=15000)
    require(response.ok, f'{action} failed (HTTP {response.status})')
    body = response.json()
    require(body.get('success'), f'{action} failed')
    return body


def prepare_git(container):
    # createProject requires both executables. No builds run here. Keep the host
    # Git and its matching loader private so newer hosts also work on Jammy.
    pak = '/opt/stateful/vibes/buildpak/current'
    runtime = pak + '/fixture-git'
    git = '/usr/bin/git'
    linked = subprocess.check_output(['ldd', git], text=True, timeout=5)
    libraries = re.findall(r'(/[^\s]+)\s+\(0x[0-9a-f]+\)', linked)
    loader, = [lib for lib in libraries if Path(lib).name.startswith('ld-linux-')]
    docker('exec', container, 'sh', '-ec', """
        test ! -e "$1" && test ! -L "$1" || exit 1
        mkdir -p "$1/git/usr/bin" "$1/dotnet" "$1/fixture-git"
    """, 'sh', pak)
    for path in [git, *libraries]:
        docker('cp', '-L', path, f'{container}:{runtime}/{Path(path).name}')
    wrapper = f'#!/bin/sh\nexec "{runtime}/{Path(loader).name}" --library-path "{runtime}" "{runtime}/git" "$@"\n'
    docker('exec', container, 'sh', '-ec', """
        cd "$1"
        printf '%s' "$2" > git/usr/bin/git
        chmod 755 git/usr/bin/git
        ln -s /bin/false dotnet/dotnet
        printf '%s\\n' '{"pakFormat":1,"base":"jammy","version":"fixture"}' > manifest.json
    """, 'sh', pak, wrapper)
    version = docker('exec', '-u', 'phvalheim', container, pak + '/git/usr/bin/git', '--version')
    require(version.startswith('git version '), 'fixture Git could not start')


def prepare(page, container, admin):
    state = api(page, admin, 'state')
    require(not state['jobs'] and not state['worldsWithServerFiles'], 'expected an idle fixture without games')
    rows = docker('exec', container, 'mysql', '-NBr', '-uroot', 'phvalheim', '-e', """
        SELECT COUNT(*), COALESCE(SUM(kind='gemini' AND label='IDE fixture'
            AND base_url='http://127.0.0.1:18999' AND model='fixture-flash'
            AND api_key='' AND enabled=1 AND is_default=1),0) FROM ai_providers;
        SELECT COUNT(*) FROM hv_projects WHERE namespace != 'Fixture' OR name NOT REGEXP '^IdeTest[0-9a-f]{12}$';
    """)
    fresh = rows == '0\t0\n0' and not state['installed'] and not state['projectCount']
    require(fresh or rows == '1\t1\n0', 'expected fresh presentation data or a previous IDE test')
    provider = Path(__file__).resolve().parent / 'fixtures/vibes-turn-loop-provider.php'
    router = '/tmp/vibes-turn-loop-provider.php'
    if fresh and not state['pak']['present']:
        prepare_git(container)
    if fresh:
        docker('cp', str(provider), container + ':' + router)
        docker('exec', container, 'chmod', '644', router)
        docker('exec', container, 'php', '-r', """
            require "/opt/stateless/nginx/www/includes/phvalheim-frontend-config.php";
            require "/opt/stateless/nginx/www/includes/vibes.php";
            $d = vibesSettingsDefaults();
            $d["author"]["namespace"] = "Fixture";
            $d["agent"]["auto_build"] = $d["agent"]["auto_commit"] = false;
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE settings SET setupComplete=2, vibesInstalled=1, vibesNoticeShown=1,
                whatsNewShownVersion=?, vibesSettings=?")->execute([getenv("phvalheimVersion"), json_encode($d)]);
            $pdo->prepare("INSERT INTO ai_providers (kind,label,base_url,api_key,model,extra_headers,
                enabled,is_default,sort_order,created_at,updated_at) VALUES (?,?,?,?,?,?,1,1,0,NOW(),NOW())")
                ->execute(["gemini","IDE fixture","http://127.0.0.1:18999","","fixture-flash","{}"]);
            $pdo->commit();
        """)
    docker('exec', '-u', 'phvalheim', container, 'mkdir', '-p', '/tmp/vibes-turn-fixture')
    listening = docker('exec', container, 'php', '-r', 'echo (int)(bool)@fsockopen("127.0.0.1",18999);')
    if listening == '0':
        docker('exec', '-d', '-u', 'phvalheim', container, 'php', '-S', '127.0.0.1:18999', router)
    docker('exec', container, 'php', '-r', """
        for ($i=0;$i<50;$i++) {
            $data = @file_get_contents("http://127.0.0.1:18999/");
            if (str_contains((string)$data,"fixture-flash")) exit(0);
            usleep(100000);
        }
        exit(1);
    """)
    return api(page, admin, 'createProject', {
        'name': 'IdeTest' + uuid.uuid4().hex[:12], 'namespace': 'Fixture', 'template': 'basic-plugin',
        'description': 'Fixture passage'
    })['project']['id']


def open_code(page, admin, project):
    page.goto(admin + '/hugins_vibes.php')
    page.wait_for_function("document.body.dataset.vbReady === '1'")
    page.evaluate('id => Vibes.workspace.select(id)', project)
    page.locator('#vbTabs [data-tab="code"]').click()
    expect(page.locator('#viEmpty')).to_be_visible()
    page.locator(f'#viExplorer [data-path="{PLUGIN}"]').click()
    expect(page.locator('#viEditor.ace_editor')).to_be_visible()
    expect(page.locator('#viStatus')).to_contain_text(PLUGIN)
    page.wait_for_function("ace.edit('viEditor').session.getMode().$id === 'ace/mode/csharp'")


def value(page, expected):
    page.wait_for_function("s => ace.edit('viEditor').getValue() === s", arg=expected)


def tab(page, path):
    return page.locator(f'#viTabs button[title="{path}"]')


def check_tabs(page, source, readme):
    value(page, source)
    expect(page.locator('#viSave')).to_be_disabled()
    expect(page.locator('#viEditor .ace_text-input')).to_be_focused()
    page.keyboard.press('Control+Home')
    page.keyboard.press('Control+Space')
    expect(page.locator('.ace_autocomplete .ace_line').first).to_be_visible()
    page.keyboard.press('Escape')
    page.keyboard.press('Control+End')
    page.keyboard.insert_text('// temporary')
    value(page, source + '// temporary')
    expect(tab(page, PLUGIN)).to_contain_text('●')

    page.keyboard.press('Control+p')
    quick = page.locator('#viExplorer input')
    expect(quick).to_be_focused()
    quick.fill(README)
    quick.press('Enter')
    expect(page.locator('#viStatus')).to_contain_text(README)
    value(page, readme)
    page.keyboard.press('Control+End')
    page.keyboard.insert_text('draft')
    value(page, readme + 'draft')
    expect(page.locator('#viTabs .vi-tab')).to_have_count(2)
    page.locator('#vbTabs [data-tab="build"]').click()
    page.locator('#vbTabs [data-tab="code"]').click()
    for path, text, suffix in [(PLUGIN, source, '// temporary'), (README, readme, 'draft')]:
        expect(tab(page, path)).to_contain_text('●')
        tab(page, path).click()
        value(page, text + suffix)
        expect(page.locator('#viSave')).to_be_enabled()
        page.keyboard.press('Control+z')
        value(page, text)
        expect(page.locator('#viSave')).to_be_disabled()
        expect(tab(page, path)).not_to_contain_text('●')


def find(page, text):
    page.locator('#viFind').click()
    field = page.locator('#viEditor .ace_search_form input')
    field.fill(text)
    field.press('Enter')
    page.wait_for_function("s => ace.edit('viEditor').getSelectedText() === s", arg=text)
    field.press('Escape')
    expect(field).to_be_hidden()


def check_search(page, readme):
    find(page, 'Fixture passage')
    page.locator('#viReplace').click()
    search = page.locator('#viEditor .ace_search_form input')
    expect(search).to_have_value('Fixture passage')
    page.locator('#viEditor .ace_replace_form input').fill('Unsaved passage')
    page.locator('#viEditor [action="replaceAll"]').click()
    value(page, readme.replace('Fixture passage', 'Unsaved passage'))
    search.press('Escape')
    expect(search).to_be_hidden()
    tab(page, PLUGIN).click()
    explorer = page.locator('#viExplorer')
    explorer.get_by_role('button', name='Contents').click()
    query = explorer.get_by_label('Search project contents')
    query.fill('Unsaved passage')
    query.press('Enter')
    expect(page.locator('#viSearchNote')).to_contain_text(re.compile(r'^1 match\b'))
    expect(page.locator('#viFileList .vi-file')).to_have_count(1)
    hit = page.locator(f'#viFileList [data-path="{README}"]')
    expect(hit).to_contain_text('Unsaved passage')
    hit.click()
    expect(page.locator('#viStatus')).to_contain_text(README)
    page.wait_for_function("""() => {
        const editor = ace.edit('viEditor');
        return editor.session.getLine(editor.getCursorPosition().row) === 'Unsaved passage';
    }""")
    page.keyboard.press('Control+z')
    value(page, readme)
    query.press('Escape')


def check_diagnostics(page):
    error = {'file': PLUGIN, 'line': 9, 'col': 9, 'severity': 'error',
             'code': 'CS1002', 'message': 'Fixture diagnostic'}
    page.evaluate('e => Vibes.buildTab.applyBuildEvent(e)', {
        'type': 'build', 'ok': False, 'errors': [error], 'diagnostics': [error], 'warnings': 0, 'ms': 1
    })
    page.locator('#viProblems').click()
    issue = page.locator('#viIssues .vi-issue')
    expect(issue).to_have_count(1)
    expect(issue).to_contain_text('CS1002')
    issue.click()
    expect(page.locator('#viStatus')).to_contain_text(PLUGIN)
    page.wait_for_function("""() => {
        const editor = ace.edit('viEditor'), pos = editor.getCursorPosition();
        return pos.row === 8 && pos.column === 8 && editor.session.getAnnotations().some(a =>
            a.row === 8 && a.column === 8 && a.type === 'error' && a.text.includes('Fixture diagnostic'));
    }""")
    expect(page.locator('#viEditor .ace_gutter .ace_error:visible').first).to_be_visible()


def screenshot(page, layout):
    directory = os.environ.get('PHV_IDE_SCREENSHOTS')
    if directory:
        Path(directory).mkdir(parents=True, exist_ok=True)
        page.screenshot(path=Path(directory) / f'vibes-ide-{layout}.png', animations='disabled')


def check_layout(page):
    root = page.locator('#vbIde')
    files, assist = page.locator('#viExplorer'), page.locator('#viAssist')
    for side, panel, delta in [('left', files, 36), ('right', assist, -36)]:
        expect(panel).to_be_visible()
        before = panel.bounding_box()['width']
        bar = page.locator('#vi' + side.title()).bounding_box()
        x, y = bar['x'] + bar['width'] / 2, bar['y'] + bar['height'] / 2
        page.mouse.move(x, y)
        page.mouse.down()
        page.mouse.move(x + delta, y, steps=5)
        page.mouse.up()
        width = root.evaluate("(el, side) => el.style.getPropertyValue('--vi-' + side)", side)
        require(width.endswith('px') and panel.bounding_box()['width'] > before + 10, f'{side} resize failed')

    focus = page.locator('#viFocus')
    focus.click()
    expect(page.locator('#vbIde.vi-focus')).to_be_visible()
    require(root.bounding_box()['width'] >= DESKTOP['width'] - 2, 'focus did not expand the IDE')
    page.keyboard.press('Escape')
    expect(focus).to_have_attribute('aria-pressed', 'false')
    page.set_viewport_size({'width': 390, 'height': 844})
    expect(page.locator('#vbIde.vi-narrow')).to_be_visible()
    expect(files).to_be_hidden()
    expect(assist).to_be_hidden()
    editor = page.locator('#viEditor')
    expect(editor).to_be_visible()
    width = editor.bounding_box()['width']
    require(300 <= width <= 390, 'narrow editor does not fit the screen')
    expect(page.locator('#viSave')).to_be_in_viewport()
    screenshot(page, 'narrow')
    page.locator('#viFiles').click()
    expect(files).to_be_visible()
    expect(assist).to_be_hidden()
    page.locator('#viHugin').click()
    expect(assist).to_be_visible()
    expect(files).to_be_hidden()
    require(editor.bounding_box()['width'] == width, 'overlay squeezed the narrow editor')
    page.locator('#viHugin').click()
    expect(assist).to_be_hidden()
    page.set_viewport_size(DESKTOP)
    expect(files).to_be_visible()
    expect(assist).to_be_visible()


def check_assist(page, admin, project, original):
    pane = page.locator('#viAssist')
    ask = pane.get_by_role('button', name='Ask Hugin')
    accept = pane.get_by_role('button', name='Accept')
    result = pane.get_by_role('region', name='Hugin response')
    mode = pane.get_by_label('Hugin mode')
    source = original['content']
    url = admin + '/vibesAPI.php?action=ideAssist'
    find(page, 'Fixture passage')
    with page.expect_response(url) as explanation:
        ask.click()
    request = explanation.value.request.post_data_json
    require(explanation.value.ok and request['id'] == project and request['path'] == PLUGIN
            and request['mode'] == 'explain' and request['source'] == 'Fixture passage'
            and request['startLine'] == 9 and 'CS1002' in request['diagnostics'],
            'explanation did not use the selection and build context')
    expect(result).to_have_text(ANSWER)
    expect(accept).to_be_hidden()
    value(page, source)

    mode.select_option('edit')
    pane.get_by_label('Instructions for Hugin').fill('Summarize this passage.')

    # Hold the real provider response until after the buffer has changed.
    def delay_reply(route):
        response = route.fetch(timeout=10000, max_redirects=0)
        page.evaluate("ace.edit('viEditor').focus()")
        page.keyboard.press('Control+End')
        page.keyboard.insert_text('// pending')
        route.fulfill(response=response)

    page.route(url, delay_reply, times=1)
    with page.expect_response(url) as stale:
        ask.click()
    require(stale.value.json()['replacement'] == ANSWER, 'missing delayed provider reply')
    expect(pane.get_by_role('status')).to_contain_text('changed')
    expect(accept).to_be_hidden()
    expect(result).to_be_hidden()
    value(page, source + '// pending')
    page.keyboard.press('Control+z')
    value(page, source)

    find(page, 'Fixture passage')
    with page.expect_response(url) as preview:
        ask.click()
    request = preview.value.request.post_data_json
    require(preview.value.ok and request['mode'] == 'edit' and request['source'] == 'Fixture passage',
            'edit did not target the selected passage')
    expect(result.locator('.vb-diff-line.del')).to_contain_text('Fixture passage')
    expect(result.locator('.vb-diff-line.add')).to_contain_text(ANSWER)
    expect(accept).to_be_enabled()
    expect(page.locator('#viSave')).to_be_disabled()
    value(page, source)
    screenshot(page, 'desktop')
    accept.click()
    edited = source.replace('Fixture passage', ANSWER, 1)
    value(page, edited)
    expect(page.locator('#viSave')).to_be_enabled()
    require(api(page, admin, f'file&id={project}&path={PLUGIN}')['content'] == source,
            'accept wrote to disk before save')
    page.evaluate("ace.edit('viEditor').focus()")
    page.keyboard.press('Control+z')
    value(page, source)
    expect(page.locator('#viSave')).to_be_disabled()
    page.keyboard.press('Control+Shift+z')
    value(page, edited)
    return edited


def check_save(page, admin, project, original, edited):
    url = admin + '/vibesAPI.php?action=saveFile'
    history = f'gitLog&id={project}'
    file = f'file&id={project}&path={PLUGIN}'
    before = api(page, admin, history)['log']
    require(len(before) == 1, 'expected just the initial template commit')
    with page.expect_response(url) as saved:
        page.keyboard.press('Control+s')
    response = saved.value
    require(response.ok and response.request.post_data_json['revision'] == original['revision'],
            'Ctrl+S did not submit the original revision')
    commit = response.json()['commit']
    expect(tab(page, PLUGIN)).not_to_contain_text('●')
    expect(page.locator('#viSave')).to_be_disabled()
    log = api(page, admin, history)['log']
    disk = api(page, admin, file)
    require(commit['ok'] and commit['hash'] and log[0]['short'] == commit['hash']
            and PLUGIN in log[0]['message'] and log[1:] == before and disk['content'] == edited,
            'save did not persist the accepted change in a new Git commit')

    other = original['content']
    competing = api(page, admin, 'saveFile', {
        'id': project, 'path': PLUGIN, 'content': other, 'revision': disk['revision']
    })
    require(competing['commit']['ok'] and competing['commit']['hash'], 'second writer failed')
    page.keyboard.press('Control+End')
    page.keyboard.insert_text('// local')
    value(page, edited + '// local')
    with page.expect_response(url) as conflict:
        page.keyboard.press('Control+s')
    response = conflict.value
    require(response.status == 409 and response.request.post_data_json['revision'] == disk['revision']
            and response.json()['success'] is False, 'stale revision did not get HTTP 409')
    expect(page.locator('#vbToasts .vb-toast.err')).to_contain_text('file changed')
    expect(page.locator('#viSave')).to_be_enabled()
    value(page, edited + '// local')
    require(api(page, admin, file)['content'] == other
            and api(page, admin, history)['log'][0]['short'] == competing['commit']['hash'],
            'rejected save overwrote the other writer or committed changes')


def main():
    container, admin = fixture()
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        page = browser.new_page(viewport=DESKTOP)
        page.set_default_timeout(10000)
        errors = []
        page.on('pageerror', lambda error: errors.append(str(error)))
        page.route('**/*', lambda route: route.continue_() if route.request.url.startswith(admin + '/')
                   else route.abort())
        project = prepare(page, container, admin)
        open_code(page, admin, project)
        original = api(page, admin, f'file&id={project}&path={PLUGIN}')
        readme = api(page, admin, f'file&id={project}&path={README}')
        check_tabs(page, original['content'], readme['content'])
        check_search(page, readme['content'])
        check_diagnostics(page)
        check_layout(page)
        edited = check_assist(page, admin, project, original)
        check_save(page, admin, project, original, edited)
        require(not errors, f'uncaught browser errors: {errors}')
        browser.close()
        print(f'PASS Vibes IDE project {project}')


if __name__ == '__main__':
    main()
