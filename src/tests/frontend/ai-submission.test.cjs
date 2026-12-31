// 実行: node --test tests/frontend/ai-submission.test.cjs
const { test, beforeEach } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const ts = require('typescript');

const source = fs.readFileSync(path.join(__dirname, '../../resources/ts/utils/aiSubmission.ts'), 'utf8');
const code = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2020 },
}).outputText;
const submission = {};
new Function('exports', 'require', code)(submission, require);
const { createAiSubmission, submissionKey } = submission;
const key = submissionKey(1, '2023_aki_1', '1_1_0');

beforeEach(() => {
    const values = new Map();
    global.sessionStorage = {
        getItem: key => values.get(key) ?? null,
        setItem: (key, value) => values.set(key, value),
        removeItem: key => values.delete(key),
    };
});

function server() {
    const calls = [];
    const warnings = [];
    const saved = new Map();
    const api = {
        status: async id => ({ status: 'idle', saved: saved.has(id) }),
        results: async () => Array.from(saved.values()),
        post: async (input, id) => { saved.set(id, input); },
    };
    const open = (scope = key) => createAiSubmission(scope, {
        status: id => api.status(id),
        results: () => api.results(),
        post: (input, id) => {
            calls.push({ input, id });
            return api.post(input, id);
        },
    }, message => warnings.push(message));
    return { calls, warnings, saved, api, open };
}

test('下書きは同じタブの利用者・試験・設問ごとに復元する', () => {
    const { open } = server();
    open().edit('質問');
    assert.equal(open().snapshot().draft.input, '質問');
    for (const scope of [
        submissionKey(2, '2023_aki_1', '1_1_0'),
        submissionKey(1, '2023_aki_2', '1_1_0'),
        submissionKey(1, '2023_aki_1', '1_2_0'),
        submissionKey(1, '2023_aki_1'),
        submissionKey(undefined, '2023_aki_1', '1_1_0'),
    ]) assert.equal(open(scope).snapshot().draft, null);
});

test('答案提出を連打しても一度だけ送信し、結果を取得して下書きを消す', async () => {
    const { open, calls } = server();
    const scope = submissionKey(1, '2023_aki_1');
    const session = open(scope);
    const answers = [{ questionCode: '1_1_0', content: ['a', 'b'] }];
    await session.refresh();
    await Promise.all([session.submit(answers), session.submit(answers)]);
    assert.equal(calls.length, 1);
    assert.deepEqual(session.snapshot().results, [answers]);
    assert.equal(open(scope).snapshot().draft, null);
});

for (const error of ['502', '503', 'timeout', 'offline']) {
    test(error + 'で未保存の場合は入力を戻し、手動再送だけを同じIDで行う', async () => {
        const { api, calls, open, warnings } = server();
        const session = open();
        await session.refresh();
        const post = api.post;
        api.post = async () => { throw Error(error); };
        await session.submit('質問');
        assert.equal(session.snapshot().phase, 'ready');
        assert.equal(session.snapshot().draft.input, '質問');
        assert.deepEqual(session.snapshot().results, []);
        assert.equal(warnings.length, 1);
        const restored = open();
        await restored.refresh();
        assert.equal(calls.length, 1);
        api.post = post;
        await restored.submit('質問');
        assert.equal(calls[0].id, calls[1].id);
        assert.equal(restored.snapshot().draft, null);
        await restored.submit('質問');
        assert.notEqual(calls[1].id, calls[2].id);
    });
}

test('保存直後の切断では結果を再取得し、同文の過去の質問と区別する', async () => {
    const { api, calls, open, saved } = server();
    saved.set('earlier', '質問');
    const session = open();
    await session.refresh();
    api.post = async (input, id) => {
        saved.set(id, input);
        throw Error('connection lost');
    };
    await session.submit('質問');
    assert.deepEqual(session.snapshot().results, ['質問', '質問']);
    assert.equal(session.snapshot().draft, null);
    assert.equal(calls.length, 1);
});

for (const step of ['status', 'results']) {
    test(step + '取得失敗時は入力を維持して送信を止め、復旧後は保存結果だけを読む', async () => {
        const { api, calls, open } = server();
        const session = open();
        await session.refresh();
        const original = api[step];
        api[step] = async () => { throw Error('offline'); };
        await session.submit('質問');
        assert.equal(session.snapshot().phase, 'unknown');
        assert.equal(open().snapshot().draft.input, '質問');
        await session.submit('質問');
        api[step] = original;
        const restored = open();
        await restored.refresh();
        assert.deepEqual(restored.snapshot().results, ['質問']);
        assert.equal(restored.snapshot().draft, null);
        assert.equal(calls.length, 1);
    });
}

test('再読み込み時に処理中ならポーリングし、画面を離れた古い応答は無視する', async t => {
    t.mock.timers.enable({ apis: ['setTimeout'] });
    const { api, open, saved, calls } = server();
    const session = open();
    await session.refresh();
    const { promise, resolve } = Promise.withResolvers();
    api.post = () => promise;
    const pending = session.submit('質問');
    session.stop();
    const restored = open();
    const status = api.status;
    api.status = async () => ({ status: 'processing' });
    await restored.refresh();
    assert.equal(restored.snapshot().phase, 'processing');
    api.status = status;
    saved.set(calls[0].id, '質問');
    t.mock.timers.tick(5000);
    await new Promise(setImmediate);
    assert.equal(restored.snapshot().phase, 'ready');
    assert.equal(restored.snapshot().draft, null);
    restored.edit('新たな質問');
    resolve();
    await pending;
    assert.equal(open().snapshot().draft.input, '新たな質問');
    assert.equal(calls.length, 1);
});

test('処理中のまま期限を超えたときは送信済みと判断せず再確認に戻す', async t => {
    t.mock.timers.enable({ apis: ['Date', 'setTimeout'] });
    const { api, open } = server();
    const session = open();
    session.edit('質問');
    api.status = async () => ({ status: 'processing' });
    await session.refresh();
    t.mock.timers.tick(120000);
    await new Promise(setImmediate);
    assert.equal(session.snapshot().phase, 'unknown');
    assert.equal(session.snapshot().draft.input, '質問');
});

test('認証切れ時は送信結果を照会せず、再ログイン後に本人の入力を復元する', async () => {
    const { api, open, warnings } = server();
    const session = open();
    await session.refresh();
    api.post = async () => { throw { isAxiosError: true, response: { status: 401 } }; };
    await session.submit('認証切れ時の質問');
    assert.equal(session.snapshot().phase, 'unknown');
    assert.equal(warnings.length, 0);
    assert.equal(open().snapshot().draft.input, '認証切れ時の質問');
});

test('429で処理中でない場合は利用制限を案内し、入力を残す', async () => {
    const { api, open, warnings } = server();
    const session = open();
    await session.refresh();
    api.post = async () => { throw { isAxiosError: true, response: { status: 429 } }; };
    await session.submit('質問');
    assert.match(warnings[0], /送信回数/);
    assert.equal(session.snapshot().phase, 'ready');
    assert.equal(open().snapshot().draft.input, '質問');
});

test('履歴の再取得中に書き始めた次の質問は消さない', async () => {
    const { api, open } = server();
    const session = open();
    await session.refresh();
    api.results = async () => { throw Error('unavailable'); };
    await session.submit('前の質問');
    assert.equal(session.snapshot().phase, 'unknown');
    session.edit('新たな質問');
    api.results = async () => ['前の質問'];
    await session.refresh();
    assert.equal(open().snapshot().draft.input, '新たな質問');
    assert.equal(open().snapshot().draft.pending, undefined);
});

test('保存済みでも空の履歴が返った場合は入力を消さず再確認できる', async () => {
    const { api, open } = server();
    const session = open();
    await session.refresh();
    api.results = async () => [];
    await session.submit('質問');
    assert.equal(session.snapshot().phase, 'unknown');
    assert.equal(open().snapshot().draft.input, '質問');
});
