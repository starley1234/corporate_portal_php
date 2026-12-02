"""Ограниченный журнал LLM: контекст задачи, повторы, сбои и приватность."""
import asyncio
import json
import multiprocessing
from concurrent.futures import ThreadPoolExecutor
from types import SimpleNamespace

import httpx
import pytest
from langchain_core.messages import HumanMessage

from prx_workers import base, llm, llm_trace, langchain_llm


@pytest.fixture(autouse=True)
def trace_dir(monkeypatch, tmp_path):
    monkeypatch.setattr(llm_trace, 'DIRECTORY', tmp_path / 'private')
    return tmp_path / 'private'


def records(path):
    return [json.loads(f.read_text()) for f in sorted(path.glob('*.json'))]


def test_pending_private_shape_and_permissions(trace_dir, caplog):
    token = base._CURRENT_JOB.set({'id': 17, 'attempts': 2, 'channel': 'specflow.parse'})
    try:
        trace = llm_trace.RequestTrace(client='http', provider='local', model='org/model', timeout=123,
            messages=[{'role': 'system', 'content': 'secret prompt'},
                      HumanMessage(content=[{'type': 'image_url', 'image_url': {'url': 'data:image/png;base64,SECRET_IMAGE'}},
                                            {'type': 'text', 'text': 'private document'}])],
            options={'temperature': 0.2, 'max_tokens': 300, 'authorization': 'SECRET_TOKEN'})
        item = records(trace_dir)[0]
        assert item['status'] == 'pending' and item['job_id'] == 17 and item['attempt'] == 2
        assert item['channel'] == 'specflow.parse' and item['request']['messages'] == 2
        assert item['request']['text_chars'] == len('secret prompt') + len('private document')
        assert item['request']['image_blocks'] == 1 and item['options'] == {'temperature': .2, 'max_tokens': 300}
        assert trace_dir.stat().st_mode & 0o777 == 0o700
        assert next(trace_dir.glob('*.json')).stat().st_mode & 0o777 == 0o600
        data = next(trace_dir.glob('*.json')).read_text() + caplog.text
        for secret in ('secret prompt', 'private document', 'SECRET_TOKEN', 'SECRET_IMAGE'):
            assert secret not in data
        trace.finish('success', usage={'prompt_tokens': 5, 'completion_tokens': 2})
        assert records(trace_dir)[0]['status'] == 'success'
        assert records(trace_dir)[0]['usage'] == {'prompt_tokens': 5, 'completion_tokens': 2}
    finally:
        base._CURRENT_JOB.reset(token)


def test_rotation_counts_started_requests_not_last_updates(monkeypatch, trace_dir):
    monkeypatch.setattr(llm_trace, 'MAX_RECORDS', 3)
    traces = [llm_trace.RequestTrace(client='http', provider='p', model='m', messages=[]) for _ in range(4)]
    assert len(records(trace_dir)) == 3
    assert traces[0].record['request_id'] not in {r['request_id'] for r in records(trace_dir)}
    traces[0].finish('failed', ValueError('secret'))
    assert len(records(trace_dir)) == 3
    assert traces[0].record['request_id'] not in {r['request_id'] for r in records(trace_dir)}


def test_concurrent_writes_bounded(monkeypatch, trace_dir):
    monkeypatch.setattr(llm_trace, 'MAX_RECORDS', 12)
    def run(_):
        with llm_trace.RequestTrace(client='http', provider='p', model='m', messages=[]):
            pass
    with ThreadPoolExecutor(max_workers=8) as pool:
        list(pool.map(run, range(50)))
    assert len(records(trace_dir)) == 12
    assert all(r['status'] == 'success' for r in records(trace_dir))


@pytest.mark.asyncio
async def test_http_retries_and_job_context(monkeypatch, trace_dir):
    calls = []
    def respond(request):
        body = json.loads(request.content)
        calls.append(body)
        if len(calls) == 1:
            return httpx.Response(400, json={'error': 'secret from server'}, request=request)
        return httpx.Response(200, json={'choices': [{'message': {'content': 'private response'}}],
                                         'usage': {'prompt_tokens': 4, 'completion_tokens': 2}}, request=request)
    provider = llm.Provider(name='LOCAL', base_url='http://localhost/v1', model='m')
    client = llm.LlmClient({'LOCAL': provider})
    http = httpx.AsyncClient(transport=httpx.MockTransport(respond))
    monkeypatch.setattr(client, '_client_for', lambda _: http)
    token = base._CURRENT_JOB.set({'id': 77, 'attempts': 1, 'channel': 'test'})
    try:
        text, _ = await client.chat_with_usage([{'role': 'user', 'content': 'secret request'}], think=False)
        assert text == 'private response'
        out = records(trace_dir)
        assert len(out) == 2
        assert [r['status'] for r in out] == ['failed', 'success']
        assert [r['http_status'] for r in out] == [400, 200] and all(r['job_id'] == 77 for r in out)
        assert out[1]['finish_reason'] == 'stop'
        assert all(r['model'] == 'm' for r in out)
        data = ''.join(f.read_text() for f in trace_dir.glob('*.json'))
        assert not any(secret in data for secret in ['secret request', 'secret from server', 'private response'])
    finally:
        base._CURRENT_JOB.reset(token)
        await http.aclose()


@pytest.mark.asyncio
async def test_401_and_cancelled_requests_are_not_success(monkeypatch, trace_dir):
    provider = llm.Provider(name='LOCAL', base_url='http://localhost/v1', model='m')
    client = llm.LlmClient({'LOCAL': provider})
    http = httpx.AsyncClient(transport=httpx.MockTransport(lambda req: httpx.Response(401, text='secret', request=req)))
    monkeypatch.setattr(client, '_client_for', lambda _: http)
    try:
        with pytest.raises(llm.LlmConfigError):
            await client._post_chat(provider, {'model': 'm', 'messages': []})
        assert records(trace_dir)[0]['http_status'] == 401
        assert records(trace_dir)[0]['error_type'] == 'LlmConfigError'
    finally:
        await http.aclose()
    with pytest.raises(asyncio.CancelledError):
        with llm_trace.RequestTrace(client='test', provider='p', model='m', messages=[]):
            raise asyncio.CancelledError()
    assert records(trace_dir)[-1]['status'] == 'cancelled'


@pytest.mark.asyncio
async def test_langchain_parsing_error_and_concurrent_context(monkeypatch, trace_dir):
    class Fake:
        async def ainvoke(self, messages):
            await asyncio.sleep(0)
            return {'parsed': None, 'raw': SimpleNamespace(content='sensitive answer'),
                    'parsing_error': ValueError('sensitive error')}
    monkeypatch.setattr(langchain_llm, '_structured', lambda *a: Fake())
    monkeypatch.setenv('DEFAULT_LLM_MODEL', 'local::model')
    async def run(job_id):
        token = base._CURRENT_JOB.set({'id': job_id, 'attempts': 3, 'channel': 'invoice'})
        try:
            result = await langchain_llm.arun_structured_messages_raw(dict, [HumanMessage(content='secret')])
            assert result['error'] == 'ValueError'
        finally:
            base._CURRENT_JOB.reset(token)
    await asyncio.gather(run(1), run(2))
    out = records(trace_dir)
    assert {r['job_id'] for r in out} == {1, 2}
    assert all(r['status'] == 'failed' and r['error_type'] == 'ValueError' for r in out)
    assert all(r['client'] == 'langchain' and r['schema'] == 'dict' for r in out)
    assert 'sensitive' not in ''.join(f.read_text() for f in trace_dir.glob('*.json'))


def test_disk_failure_does_not_fail_the_llm_call(monkeypatch, tmp_path, caplog):
    bad = tmp_path / 'not_a_directory'
    bad.write_text('x')
    monkeypatch.setattr(llm_trace, 'DIRECTORY', bad)
    with llm_trace.RequestTrace(client='http', provider='p', model='m', messages=[]):
        pass
    assert 'запись недоступна' in caplog.text


@pytest.mark.asyncio
async def test_structured_failure_preserves_original_error_class(monkeypatch, trace_dir):
    class ValidationProblem(Exception):
        pass
    class Fake:
        async def ainvoke(self, messages):
            return {'parsed': None, 'raw': None, 'parsing_error': ValidationProblem('private')}
    monkeypatch.setattr(langchain_llm, '_structured', lambda *a: Fake())
    with pytest.raises(ValueError, match='no structured output'):
        await langchain_llm.arun_structured(dict, 'system', 'private document')
    assert records(trace_dir)[0]['error_type'] == 'ValidationProblem'
    assert 'private' not in next(trace_dir.glob('*.json')).read_text()


def test_missing_file_lock_does_not_break_requests(monkeypatch, caplog):
    monkeypatch.setattr(llm_trace, 'fcntl', None)
    with llm_trace.RequestTrace(client='http', provider='p', model='m', messages=[]):
        pass
    assert 'запись недоступна' in caplog.text


def test_sensitive_model_label_is_not_recorded(trace_dir):
    with llm_trace.RequestTrace(client='http', provider='p', model='http://user:supersecret@host/?key=token', messages=[]):
        pass
    data = next(trace_dir.glob('*.json')).read_text()
    assert 'supersecret' not in data and 'token' not in data
    assert records(trace_dir)[0]['model'] == '[redacted]'


def _process_writes():
    for _ in range(15):
        with llm_trace.RequestTrace(client='http', provider='p', model='m', messages=[]):
            pass


def test_multiple_worker_processes_share_rotation(monkeypatch, trace_dir):
    if 'fork' not in multiprocessing.get_all_start_methods():
        pytest.skip('requires fork')
    monkeypatch.setattr(llm_trace, 'MAX_RECORDS', 12)
    ctx = multiprocessing.get_context('fork')
    processes = [ctx.Process(target=_process_writes) for _ in range(3)]
    for process in processes:
        process.start()
    for process in processes:
        process.join(15)
        if process.is_alive():
            process.terminate()
            process.join()
            pytest.fail('worker process deadlocked on trace lock')
        assert process.exitcode == 0
    assert len(records(trace_dir)) == 12
