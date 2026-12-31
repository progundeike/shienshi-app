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
