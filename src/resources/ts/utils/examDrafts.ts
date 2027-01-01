import type { Answer } from "../types/form";

// 既存の答案と同じキー・配列形式を使用する。
const answerPrefix = "formData-";
const questionPrefix = "aiQuestion-";
const answerKey = (exam: string) => answerPrefix + exam.replace(/_/g, "-");
const questionKey = (exam: string) => questionPrefix + exam.replace(/_/g, "-");

function read(key: string) {
    try {
        return JSON.parse(sessionStorage.getItem(key) ?? "null");
    } catch {
        return null;
    }
}

function write(key: string, value: unknown) {
    try {
        if (value === null) sessionStorage.removeItem(key);
        else sessionStorage.setItem(key, JSON.stringify(value));
    } catch {
        // 保存領域を使えない場合も、画面上での入力と送信は続けられる。
    }
}

export function readAnswers(exam: string): Answer[] {
    const answers = read(answerKey(exam));
    return Array.isArray(answers) ? answers : [];
}

export function saveAnswers(exam: string, answers: Answer[] | null) {
    write(answerKey(exam), answers);
}

function readQuestions(exam: string): Record<string, string> {
    const data = read(questionKey(exam));
    return data && typeof data === "object" && !Array.isArray(data) ? data : {};
}

export function readQuestion(exam: string, question: string): string {
    const message = readQuestions(exam)[question];
    return typeof message === "string" ? message : "";
}

export function saveQuestion(exam: string, question: string, message: string) {
    // 同じ試験の別カードで編集した内容を上書きしないよう、更新直前に読む。
    const questions = readQuestions(exam);
    if (message) questions[question] = message;
    else delete questions[question];
    write(questionKey(exam), Object.keys(questions).length ? questions : null);
}

export function clearExamDrafts(exam: string) {
    write(answerKey(exam), null);
    write(questionKey(exam), null);
}

export function clearAllExamDrafts() {
    try {
        for (const key of Object.keys(sessionStorage)) {
            if (
                key.startsWith(answerPrefix) ||
                key.startsWith(questionPrefix)
            ) {
                write(key, null);
            }
        }
    } catch {
        // 保存領域を参照できなくてもログアウトは完了させる。
    }
}
