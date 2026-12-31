import { isAxiosError } from "axios";

export function submissionError(error: unknown) {
    const status = isAxiosError(error) ? error.response?.status : undefined;
    // 認証切れの案内と画面遷移はRouterに任せる。
    if (status === 401) return;
    if (status === 422) return "入力内容や文字数を確認してください。";
    if (status === 429)
        return "現在送信できません。入力内容を残しています。時間をおいてお試しください。";
    return "送信結果を確認できませんでした。入力内容は残っています。再送前に結果をご確認ください。";
}
