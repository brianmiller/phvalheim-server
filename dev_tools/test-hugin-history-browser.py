#!/usr/bin/env python3
# requires: manual
"""Ask Hugin history on a disposable PHV_PRESENTATION_FIXTURE from fixture_presentation.py."""
import json
import os
import re
import subprocess
import time
from pathlib import Path
from urllib.parse import urljoin

from playwright.sync_api import Error, expect, sync_playwright

from fixture_analytics import assert_isolated


PROVIDER = {
    'kind': 'openai_compatible', 'label': 'History fixture',
    'base_url': 'http://127.0.0.1:18999/v1', 'model': 'old-model', 'enabled': 1,
}


def docker(*args, timeout=10):
    return subprocess.check_output(['docker', *args], text=True, timeout=timeout).strip()


def inspect_fixture(fixture, target):
    name = fixture['name']
    if not re.fullmatch(r'phv-presentation-[0-9a-f]{8}', name):
        raise RuntimeError('Expected a disposable presentation fixture')
    info = json.loads(docker('inspect', '--type=container', target))[0]
    assert_isolated(info)
    volumes = [m.get('Name') for m in info['Mounts'] if m['Destination'] == '/opt/stateful']
    if (info['Name'] != '/' + name or not info['State']['Running']
            or fixture['volume'] != name + '-data' or volumes != [fixture['volume']]):
        raise RuntimeError('Unexpected presentation container or data volume')
    binding, = info['NetworkSettings']['Ports']['8081/tcp']
    if binding['HostIp'] != '127.0.0.1':
        raise RuntimeError('Expected a loopback-only admin port')
    return info['Id'], 'http://127.0.0.1:' + binding['HostPort']


def existing_provider_id(container):
    rows = docker('exec', container, 'mysql', '-N', '-B', '-uroot', 'phvalheim', '-e',
                  'SELECT id, kind, label, base_url, model, enabled FROM ai_providers').splitlines()
    if not rows:
        return None
    provider_id, *fields = rows[0].split('\t')
    expected = [str(PROVIDER[key]) for key in ('kind', 'label', 'base_url', 'model', 'enabled')]
    if len(rows) != 1 or fields != expected or not re.fullmatch(r'[1-9][0-9]*', provider_id):
        raise RuntimeError('Expected no providers or only the matching History fixture provider')
    return int(provider_id)


def start_provider(container):
    listening = docker('exec', container, 'php', '-r',
                       'echo @fsockopen("127.0.0.1", 18999, $errno, $errstr, 1) ? "yes" : "no";')
    if listening == 'no':
        folder = '/tmp/hugin-fixture'
        source = Path(__file__).parent / 'fixtures/hugin-provider.php'
        docker('exec', container, 'mkdir', '-p', folder)
        docker('cp', str(source), container + ':' + folder + '/hugin-provider.php')
        docker('exec', '-w', folder, container, 'sh', '-ec', "echo '{}' > hugin-provider.json")
        docker('exec', '-d', '-w', folder, container, 'php', '-S', '127.0.0.1:18999', 'hugin-provider.php')
    docker('exec', container, 'php', '-r', '''
        for ($i = 0; $i < 40; ++$i) {
            $models = @file_get_contents("http://127.0.0.1:18999/v1/models");
            if ((json_decode($models, true)["data"][0]["id"] ?? "") === "old-model") exit(0);
            usleep(100000);
        }
        exit(1);
    ''')


def open_panel(page, provider_id):
    with page.expect_response(lambda r: '/adminAPI.php?action=aiHistory' in r.url) as history:
        page.locator('#aiHelperBtn').click()
    data = history.value.json()
    assert data['success'], 'Could not load saved chats'
    expect(page.locator('#aiInput')).to_be_visible()
    expect(page.locator('#aiModelSelect')).to_have_value(f'{provider_id} old-model')
    expect(page.locator('#aiChatSelect')).to_be_enabled()
    expect(page.locator('#aiChatSelect')).to_have_value(data['chat_id'] or '')
    return data


def check_turns(page, questions):
    messages = page.locator('#aiMessages .ai-message-content')
    expect(messages).to_have_text([text for q in questions for text in (q, 'Fixture reply.')])


def dashboard(context, admin, provider_id):
    page = context.new_page()
    page.set_default_timeout(10000)
    page.route(lambda url: not url.startswith(admin + '/'), lambda route: route.abort())
    page.goto(admin + '/', wait_until='domcontentloaded')
    history = open_panel(page, provider_id)
    return page, history


def send(page, question, fallback=False):
    page.locator('#aiInput').fill(question)
    if fallback:
        page.route('**/aiStream.php', lambda route: route.fulfill(status=503, body=''), times=1)
    endpoint = '/adminAPI.php?action=aiHelper' if fallback else '/aiStream.php'
    with page.expect_response(lambda r: r.url.endswith(endpoint)) as response:
        page.locator('#aiSendBtn').click()
    assert response.value.ok
    expect(page.locator('#aiSendBtn')).to_be_enabled()
    if fallback:
        request = response.value.request.post_data_json
        assert request['chat_id'] is None and request['history'] == [], 'New chat reused prior context'
        result = response.value.json()
        assert result['success'] and result['reply'] == 'Fixture reply.'
        expect(page.locator('#aiFooter')).to_contain_text('non-streaming fallback')
        assert result['chat_id'] and not result.get('history_error')
        expect(page.locator('#aiChatSelect')).to_have_value(result['chat_id'])
    else:
        content_type = response.value.headers.get('content-type', '')
        assert content_type.split(';', 1)[0].strip().lower() == 'text/event-stream', content_type
        expect(page.locator('#aiFooter')).not_to_contain_text('non-streaming fallback')

    reply = page.locator('#aiMessages .ai-message.assistant .ai-message-content')
    expect(reply).to_be_visible()
    expect(reply).to_have_text('Fixture reply.')
    expect(page.locator('#aiMessages [role="alert"]')).to_have_count(0)
    select = page.locator('#aiChatSelect')
    expect(select).to_have_value(re.compile(r'^[0-9a-f]{32}$'))
    chat_id = select.input_value()

    # Chromium may discard the SSE body. Read the saved turn with the browser's cookie.
    history = page.request.get(urljoin(page.url, 'adminAPI.php?action=aiHistory'),
                               params={'chat_id': chat_id}, timeout=5000, max_redirects=0)
    assert history.ok
    saved = history.json()
    assert saved['success'] and saved['chat_id'] == chat_id and not saved.get('history_error')
    assert saved['turns'] == [{'user': question, 'assistant': 'Fixture reply.'}]
    return chat_id


def check_pages(page, questions):
    check_turns(page, questions[-20:])
    older = page.locator('#aiOlderTurns')
    expect(older).to_be_visible()
    older.click()
    check_turns(page, questions)
    expect(older).to_be_hidden()


def restart(fixture, container, context):
    inspect_fixture(fixture, container)
    docker('restart', container, timeout=30)
    # An ephemeral host port can change on restart. Keep the same browser cookies.
    _, admin = inspect_fixture(fixture, container)
    start_provider(container)
    deadline = time.monotonic() + 60
    while time.monotonic() < deadline:
        try:
            response = context.request.get(admin + '/adminAPI.php?action=getServerSettings',
                                           timeout=2000, max_redirects=0)
            if response.ok and response.json().get('success'):
                return admin
        except (Error, ValueError):
            pass
        time.sleep(0.5)
    raise AssertionError('Fixture admin API did not recover after restart')


def main():
    fixture = json.loads(Path(os.environ['PHV_PRESENTATION_FIXTURE']).read_text())
    container, admin = inspect_fixture(fixture, fixture['name'])
    if admin != fixture['admin']:
        raise RuntimeError('Admin URL does not match the fixture port')
    provider_id = existing_provider_id(container)
    start_provider(container)
    with sync_playwright() as pw:
        browser = pw.chromium.launch()
        context = browser.new_context(viewport={'width': 1440, 'height': 1000})
        if provider_id is None:
            saved = context.request.post(admin + '/adminAPI.php?action=saveAiProvider',
                                         data={**PROVIDER, 'api_key': 'fixture-key'},
                                         max_redirects=0, timeout=10000).json()
            assert saved['success'], 'Fixture provider was not saved'
            provider_id = saved['id']
        page, initial = dashboard(context, admin, provider_id)
        assert initial['chats'] == [] and initial['turns'] == []
        first = 'Remember the first raven'
        chat = send(page, first)
        check_turns(page, [first])
        page.reload(wait_until='domcontentloaded')
        reloaded = open_panel(page, provider_id)
        assert reloaded['chat_id'] == chat
        check_turns(page, [first])

        select = page.locator('#aiChatSelect')
        page.locator('#aiNewChatBtn').click()
        expect(select).to_have_value('')
        expect(page.locator('#aiMessages .ai-message')).to_have_count(0)
        second = 'Remember the second raven'
        other_chat = send(page, second, fallback=True)
        assert other_chat != chat
        check_turns(page, [second])
        select.select_option(value=chat)
        check_turns(page, [first])

        # The context request client shares the HttpOnly history cookie with Chromium.
        assert any(c['name'] == 'phv_hugin_history' and c['httpOnly'] for c in context.cookies(admin))
        questions = [first]
        for index in range(1, 22):
            question = f'Raven observation {index}'
            result = context.request.post(admin + '/adminAPI.php?action=aiHelper', data={
                'provider_id': provider_id, 'model': 'old-model', 'chat_id': chat, 'message': question,
            }, timeout=10000, max_redirects=0).json()
            assert result['success'] and result['reply'] == 'Fixture reply.', question
            assert result['chat_id'] == chat and not result.get('history_error'), question
            questions.append(question)

        page.reload(wait_until='domcontentloaded')
        latest = open_panel(page, provider_id)
        assert latest['chat_id'] == chat and latest['more']
        check_pages(page, questions)
        select.select_option(value=other_chat)
        check_turns(page, [second])

        isolated = browser.new_context(viewport={'width': 1440, 'height': 1000})
        other_page, empty = dashboard(isolated, admin, provider_id)
        assert empty['chats'] == [] and empty['turns'] == [] and empty['chat_id'] is None
        expect(other_page.locator('#aiChatSelect option')).to_have_text(['New chat'])
        expect(other_page.locator('#aiMessages .ai-message')).to_have_count(0)
        denied = isolated.request.get(admin + '/adminAPI.php?action=aiHistory',
                                      params={'chat_id': chat}, timeout=5000, max_redirects=0).json()
        assert denied['success'] is False and not denied.get('turns') and not denied.get('chats')
        isolated.close()

        page.close()
        admin = restart(fixture, container, context)
        page, restored = dashboard(context, admin, provider_id)
        assert restored['chat_id'] == chat
        assert [row['id'] for row in restored['chats']] == [chat, other_chat]
        check_pages(page, questions)
        page.locator('#aiChatSelect').select_option(value=other_chat)
        check_turns(page, [second])
        browser.close()
        print('Ask Hugin history, fallback, pagination, isolation and restart checks passed')


if __name__ == '__main__':
    main()
