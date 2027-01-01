// 実行: node --test tests/frontend/submission-input.test.cjs
// TypeScriptは既存依存を利用。ブラウザ・DB・外部通信を使わない処理テスト。
const { test, beforeEach } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const ts = require('typescript');

function load(relativePath, dependencies = {}) {
    const filename = path.resolve(__dirname, '../../resources/ts', relativePath);
    const code = ts.transpileModule(fs.readFileSync(filename, 'utf8'), {
        compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2020, jsx: ts.JsxEmit.ReactJSX },
    }).outputText;
    const module = { exports: {} };
    new Function('module', 'exports', 'require', code)(module, module.exports, name => dependencies[name] ?? require(name));
    return module.exports;
}

const drafts = load('utils/examDrafts.ts');
const exam = '2023_aki_1';
const otherExam = '2023_aki_2';
const answers = [
    { questionCode: '1_1_0', content: '答案' },
    { questionCode: '1_2_0', content: ['ア', 'イ'] },
];

beforeEach(() => {
    global.sessionStorage = {
        getItem(key) { return this[key] ?? null; },
        setItem(key, value) { this[key] = value; },
        removeItem(key) { delete this[key]; },
    };
});

function hooks(axiosInstance) {
    const warnings = [];
    const deps = {
        react: { useCallback: fn => fn },
        './axiosInstance': { axiosInstance },
        '../utils/examDrafts': drafts,
        '../utils/submissionError': load('utils/submissionError.ts'),
        '../utils/toastUtils': { useChakraToast: () => ({
            showWarningToast: text => warnings.push(text),
            showServerErrorToast: text => warnings.push(text),
            showSuccessToast: () => {},
            showPublicUserErrorToast: text => warnings.push(text),
        }) },
    };
    return { warnings, deps, ...load('hooks/useAnswer.ts', deps).useAnswer() };
}

const failure = status => ({ isAxiosError: true, response: status ? { status } : undefined });

test('既存の答案を復元し、201で提出した試験の答案だけを消す', async () => {
    sessionStorage.setItem('formData-2023-aki-1', JSON.stringify(answers));
    drafts.saveAnswers(otherExam, answers);
    assert.deepEqual(drafts.readAnswers(exam), answers);
    const { submitAnswer } = hooks({ post: async () => ({ status: 201 }) });
    assert.equal(await submitAnswer(answers, 2023, 'aki', 1), true);
    assert.equal(sessionStorage.getItem('formData-2023-aki-1'), null);
    assert.deepEqual(drafts.readAnswers(otherExam), answers);
});

test('答案の送信失敗や想定外の応答では自動再送せず入力を保持する。401の通知はRouterに任せる', async () => {
    drafts.saveAnswers(exam, answers);
    for (const status of [401, 422, 429, 502, 503, undefined, 200]) {
        let calls = 0;
        const { submitAnswer, warnings } = hooks({ post: async () => {
            calls++;
            if (status === 200) return { status };
            throw failure(status);
        } });
        assert.equal(await submitAnswer(answers, 2023, 'aki', 1), false);
        assert.equal(calls, 1);
        assert.deepEqual(drafts.readAnswers(exam), answers);
        assert.equal(warnings.length, status === 401 ? 0 : 1);
    }
});

test('提出済みの添削結果の取得失敗を未提出扱いせず、GETのみで再取得できる', async () => {
    let posts = 0;
    let gets = 0;
    const result = [{ questionNumber: 1 }];
    const { submitAnswer, fetchCorrection } = hooks({
        post: async () => { posts++; return { status: 201 }; },
        get: async () => {
            if (++gets === 1) throw failure(503);
            return { data: gets === 2 ? result : [] };
        },
    });
    assert.equal(await submitAnswer(answers, 2023, 'aki', 1), true);
    await assert.rejects(fetchCorrection(2023, 'aki', 1));
    assert.deepEqual(await fetchCorrection(2023, 'aki', 1), result);
    assert.equal(posts, 1);
    assert.equal(await fetchCorrection(2023, 'aki', 1), null);
});

test('保存領域の破損や使用制限があっても、入力や提出を妨げない', async () => {
    sessionStorage.setItem('formData-2023-aki-1', '{');
    assert.deepEqual(drafts.readAnswers(exam), []);
    global.sessionStorage = undefined;
    assert.deepEqual(drafts.readAnswers(exam), []);
    drafts.saveAnswers(exam, answers);
    const { submitAnswer } = hooks({ post: async () => ({ status: 201 }) });
    assert.equal(await submitAnswer(answers, 2023, 'aki', 1), true);
});

test('AI質問を試験単位のJSONに保存し、成功した設問だけを消す', async () => {
    drafts.saveQuestion(exam, '1_1_0', '質問1');
    drafts.saveQuestion(exam, '1_2_0', '質問2');
    drafts.saveQuestion(otherExam, '1_1_0', '別の試験');
    assert.deepEqual(JSON.parse(sessionStorage.getItem('aiQuestion-2023-aki-1')), {
        '1_1_0': '質問1', '1_2_0': '質問2',
    });
    const { deps } = hooks({ post: async () => ({ status: 200, data: '回答' }) });
    const { sendChat } = load('hooks/useQuestion.ts', deps).useQuestion();
    assert.equal(await sendChat(exam, '1_1_0', '質問1'), '回答');
    assert.equal(drafts.readQuestion(exam, '1_1_0'), '');
    assert.equal(drafts.readQuestion(exam, '1_2_0'), '質問2');
    assert.equal(drafts.readQuestion(otherExam, '1_1_0'), '別の試験');
    drafts.saveQuestion(exam, '1_2_0', '');
    assert.equal(sessionStorage.getItem('aiQuestion-2023-aki-1'), null);
});

test('AI質問の失敗・空の回答・メンテナンス画面で入力を消さない', async () => {
    drafts.saveQuestion(exam, '1_1_0', '質問');
    for (const response of [
        failure(401), failure(429), failure(503), failure(),
        { status: 200, data: ' ' }, { status: 200, data: {} },
        { status: 200, data: '<html>', headers: { 'content-type': 'text/html' } },
    ]) {
        const { deps, warnings } = hooks({ post: async () => {
            if (response.isAxiosError) throw response;
            return response;
        } });
        const { sendChat } = load('hooks/useQuestion.ts', deps).useQuestion();
        assert.equal(await sendChat(exam, '1_1_0', '質問'), '');
        assert.equal(drafts.readQuestion(exam, '1_1_0'), '質問');
        assert.equal(warnings.length, response.response?.status === 401 ? 0 : 1);
    }
});

test('質問の送信中に同じ設問で書き始めた別の入力を消さない', async () => {
    drafts.saveQuestion(exam, '1_1_0', '送信した質問');
    const { deps } = hooks({ post: async () => {
        drafts.saveQuestion(exam, '1_1_0', '新しい質問');
        return { status: 200, data: '回答' };
    } });
    await load('hooks/useQuestion.ts', deps).useQuestion().sendChat(exam, '1_1_0', '送信した質問');
    assert.equal(drafts.readQuestion(exam, '1_1_0'), '新しい質問');
});

function saveTwoExams() {
    for (const code of [exam, otherExam]) {
        drafts.saveAnswers(code, answers);
        drafts.saveQuestion(code, '1_1_0', '未送信');
    }
    sessionStorage.setItem('exam-memo-2023-aki-1', 'メモ');
}

function checkDrafts(code, present) {
    assert.deepEqual(drafts.readAnswers(code), present ? answers : []);
    assert.equal(drafts.readQuestion(code, '1_1_0'), present ? '未送信' : '');
    assert.equal(sessionStorage.getItem('exam-memo-2023-aki-1'), 'メモ');
}

test('解き直しは削除が成功した試験の答案と質問だけを消す', async () => {
    saveTwoExams();
    let failed = true;
    const { deleteSubmittedAnswer } = hooks({ delete: async () => {
        if (failed) throw failure(503);
        return { status: 200 };
    } });
    assert.equal(await deleteSubmittedAnswer(2023, 'aki', 1), false);
    checkDrafts(exam, true);
    failed = false;
    assert.equal(await deleteSubmittedAnswer(2023, 'aki', 1), true);
    checkDrafts(exam, false);
    checkDrafts(otherExam, true);
});

function auth(status) {
    const { deps } = hooks({
        post: async () => { if (status !== 200) throw failure(status); },
        delete: async () => {
            if (status === 200) return { status };
            const error = failure(status);
            if (status === 403) error.response.data = { code: 'PUBLIC_USER_OPERATION_FORBIDDEN' };
            throw error;
        },
        get: async () => { throw failure(401); },
    });
    return load('hooks/useAuth.ts', {
        ...deps,
        jotai: { useAtom: () => [null, () => {}] },
        '../states/userAtom': {},
        '../states/loadingAtom': {},
        'react-router-dom': { useNavigate: () => () => {} },
    }).useAuth();
}

test('認証切れの検出やログアウト失敗では入力を消さない', async () => {
    saveTwoExams();
    const { getUser, logout } = auth(503);
    assert.equal(await getUser(), null);
    checkDrafts(exam, true);
    await assert.rejects(logout());
    checkDrafts(exam, true);
    checkDrafts(otherExam, true);
});

test('明示的なログアウト時には全試験の答案と質問を消し、メモは残す', async () => {
    for (const status of [200, 401, 419]) {
        saveTwoExams();
        await auth(status).logout();
        checkDrafts(exam, false);
        checkDrafts(otherExam, false);
    }
});

test('アカウント削除の成功時だけ全試験の答案と質問を消し、メモは残す', async () => {
    saveTwoExams();
    for (const status of [401, 403, 422, 503]) {
        const deletion = auth(status).deleteUser('test');
        if (status === 403) await deletion;
        else await assert.rejects(deletion, failure(status));
        checkDrafts(exam, true);
        checkDrafts(otherExam, true);
    }
    await auth(200).deleteUser('test');
    checkDrafts(exam, false);
    checkDrafts(otherExam, false);
});

// 実際のQueryClientに対して、画面の送信・再取得・削除コールバックを動かす。
function answerForm(fetchCorrection) {
    const { QueryClient } = require('@tanstack/react-query');
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const state = [];
    let cursor, effects, key;
    const { AnswerAndCorrectionForm } = load('components/organisms/AnswerAndCorrectionForm.tsx', {
        react: {
            memo: fn => fn, useCallback: fn => fn, useRef: current => ({ current }),
            useState(initial) {
                const i = cursor++;
                return [state[i] ?? initial, value => { state[i] = value; }];
            },
            useEffect: fn => effects.push(fn),
        },
        '@tanstack/react-query': {
            useQueryClient: () => client,
            useQuery({ queryKey, queryFn }) {
                if (queryKey[0] !== 'corrections') return { data: [] };
                key = queryKey;
                return {
                    data: client.getQueryData(key),
                    isError: client.getQueryState(key)?.status === 'error',
                    refetch: () => client.fetchQuery({ queryKey, queryFn }).catch(() => {}),
                };
            },
        },
        jotai: { useAtomValue: () => ({ username: 'test' }) },
        '../../states/userAtom': {},
        '../../hooks/useExam': { useExam: () => ({}) },
        '../../hooks/useAnswer': { useAnswer: () => ({
            submitAnswer: async () => true, checkAnswerProcessingStatus: async () => 'idle', fetchCorrection,
        }) },
        '@chakra-ui/react': { Box: 'Box', Button: 'Button' },
        '../pages/LoadingPage': { LoadingPage: 'Loading' },
        './DisplayCorrections': { DisplayCorrections: 'Result' },
        './QuestionAndAnswerInput': { QuestionAndAnswerInput: 'Input' },
        '../molecules/CorrectionLoadingSpinner': { CorrectionLoadingSpinner: 'Spinner' },
    });
    const render = () => {
        cursor = 0;
        effects = [];
        const tree = AnswerAndCorrectionForm({ year: 2023, season: 'aki', section: 1 });
        effects.forEach(fn => fn());
        return tree.type === require('react').Fragment ? tree.props.children[1] : tree;
    };
    render();
    return { client, key, render };
}

test('解き直し後に削除前のGETが完了しても古い添削結果を再表示しない', async () => {
    const { client, key, render } = answerForm();
    const old = [{ questionNumber: 1 }];
    client.setQueryData(key, old);
    let finish;
    const pending = client.fetchQuery({
        queryKey: key, queryFn: () => new Promise(resolve => { finish = resolve; }),
    }).catch(error => assert.ok(require('@tanstack/react-query').isCancelledError(error)));
    await render().props.onDeleted();
    assert.equal(render().type, 'Input');
    finish(old);
    await pending;
    assert.equal(render().type, 'Input');
});

test('提出後のGET失敗から再取得に成功した後、別タブで削除されたら入力画面に戻る', async () => {
    let failed = true;
    const { client, key, render } = answerForm(async () => {
        if (failed) throw failure(503);
        return [{ questionNumber: 1 }];
    });
    await render().props.onSubmitAnswer(answers);
    const alert = render();
    assert.equal(alert.props.role, 'alert');
    failed = false;
    alert.props.children.find(child => child.type === 'Button').props.onClick();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(render().type, 'Result');
    client.setQueryData(key, null);
    assert.equal(render().type, 'Input');
});

function findElement(node, type) {
    if (node?.type === type) return node;
    for (const child of require('react').Children.toArray(node?.props?.children)) {
        const match = findElement(child, type);
        if (match) return match;
    }
}

// 送信中に閉じて開き直したとき、カードが破棄された場合は入力状態も作り直す。
for (const success of [true, false]) {
    test(`送信中にAI質問を閉じて開き直し、${success ? '成功した質問を消す' : '失敗した質問を保持する'}`, async () => {
        let finish;
        const { deps } = hooks({ post: () => new Promise(resolve => { finish = resolve; }) });
        const parent = [];
        let card = [];
        let state, cursor;
        const ui = {
            react: {
                memo: fn => fn, useCallback: fn => fn, useEffect: () => {},
                useState(initial) {
                    const values = state;
                    const i = cursor++;
                    if (!(i in values)) values[i] = typeof initial === 'function' ? initial() : initial;
                    return [values[i], next => { values[i] = typeof next === 'function' ? next(values[i]) : next; }];
                },
            },
            '@chakra-ui/react': Object.fromEntries(['Box', 'Button', 'Card', 'Flex', 'IconButton', 'Textarea'].map(k => [k, k])),
        };
        const { AskToAICard } = load('components/organisms/AskToAICard.tsx', {
            ...ui, '../../utils/examDrafts': drafts,
            '../../hooks/useQuestion': load('hooks/useQuestion.ts', deps),
            '../atoms/DialogueBox': { DialogueBox: 'Dialogue' },
            '../molecules/ChatLoadingSpinner': { ChatLoadingSpinner: 'Spinner' },
        });
        const { DisplayAskToAICard } = load('components/molecules/DisplayAskToAICard.tsx', {
            ...ui, '../organisms/AskToAICard': { AskToAICard },
        });
        const render = () => {
            state = parent; cursor = 0;
            const tree = DisplayAskToAICard({ examCode: exam, questionCode: '1_1_0' });
            const child = findElement(tree, AskToAICard);
            if (!child) card = [];
            state = card; cursor = 0;
            return { open: findElement(tree, 'Button'), body: child && AskToAICard(child.props) };
        };
        render().open.props.onClick();
        findElement(render().body, 'Textarea').props.onChange({ target: { value: '質問' } });
        const sending = findElement(render().body, 'Button').props.onClick();
        findElement(render().body, 'IconButton').props.onClick();
        render().open.props.onClick();
        render();
        finish(success ? { status: 200, data: '回答' } : { status: 503 });
        await sending;
        const body = render().body;
        assert.equal(findElement(body, 'Textarea').props.value, success ? '' : '質問');
        assert.equal(drafts.readQuestion(exam, '1_1_0'), success ? '' : '質問');
        assert.equal(!!findElement(body, 'Dialogue'), success);
    });
}
