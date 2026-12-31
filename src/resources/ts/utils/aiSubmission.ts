import { isAxiosError } from "axios";

type Phase = "checking" | "ready" | "sending" | "processing" | "unknown";
type Draft<T> = {
    input: T;
    pending?: { id: string; input: T };
};
type State<T, R> = {
    draft: Draft<T> | null;
    results: R[];
    phase: Phase;
};

type Api<T, R> = {
    status: (
        id?: string,
    ) => Promise<{ status: "processing" | "idle"; saved?: boolean }>;
    results: () => Promise<R[]>;
    post: (input: T, id: string) => Promise<void>;
};

export const submissionKey = (
    userId: number | undefined,
    exam: string,
    question?: string,
) => JSON.stringify(["ai-draft", userId ?? "guest", exam, question]);

function readDraft<T>(key: string): Draft<T> | null {
    try {
        const value = JSON.parse(sessionStorage.getItem(key) ?? "null");
        if (
            value &&
            (typeof value.input === "string" || Array.isArray(value.input))
        ) {
            if (value.pending && typeof value.pending.id !== "string")
                return { input: value.input };
            return value;
        }
    } catch {
        // ストレージを利用できない場合も画面上での入力は継続できる。
    }
    return null;
}

// 開発環境のHTTP接続でも使えるよう、送信IDはgetRandomValuesで生成する。
function requestId() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, "0")).join(
        "",
    );
    return [
        hex.slice(0, 8),
        hex.slice(8, 12),
        hex.slice(12, 16),
        hex.slice(16, 20),
        hex.slice(20),
    ].join("-");
}

export function createAiSubmission<T, R>(
    key: string,
    api: Api<T, R>,
    warn: (message: string) => void,
) {
    let state: State<T, R> = {
        draft: readDraft<T>(key),
        results: [],
        phase: "checking",
    };
    const listeners = new Set<() => void>();
    let generation = 0;
    let timer: ReturnType<typeof setTimeout> | undefined;

    function update(changes: Partial<State<T, R>>) {
        state = { ...state, ...changes };
        if ("draft" in changes) {
            try {
                if (state.draft)
                    sessionStorage.setItem(key, JSON.stringify(state.draft));
                else sessionStorage.removeItem(key);
            } catch {
                warn(
                    "下書きを保存できません。ページを再読み込みしないでください。",
                );
            }
        }
        listeners.forEach((notify) => notify());
    }

    function stop() {
        ++generation;
        clearTimeout(timer);
    }

    // 送信の成否が不明なときに自動で行うのは照会だけ。POSTはユーザー操作に限る。
    async function check(
        token: number,
        deadline: number,
        failureMessage?: string,
    ) {
        const pending = state.draft?.pending;
        try {
            const status = await api.status(pending?.id);
            if (generation !== token) return;
            if (status.status === "processing") {
                if (Date.now() >= deadline)
                    throw new Error("Processing timeout");
                update({ phase: "processing" });
                timer = setTimeout(
                    () => void check(token, deadline, failureMessage),
                    5000,
                );
                return;
            }
            if (
                status.status !== "idle" ||
                (pending && typeof status.saved !== "boolean")
            ) {
                throw new Error("Unknown submission status");
            }
            const results = await api.results();
            if (generation !== token) return;
            if (pending && status.saved) {
                if (!results.length) throw new Error("Missing saved result");
                // 照会中に編集された下書きは消さない。
                const input = state.draft!.input;
                const edited =
                    JSON.stringify(input) !== JSON.stringify(pending.input);
                update({
                    results,
                    phase: "ready",
                    draft: edited ? { input } : null,
                });
            } else {
                update({ results, phase: "ready" });
                if (pending)
                    warn(
                        failureMessage ??
                            "送信は完了していません。入力内容を確認し、再度送信してください。",
                    );
            }
        } catch (error) {
            if (generation !== token) return;
            update({ phase: "unknown" });
            if (isAxiosError(error) && error.response?.status === 401) return;
            warn(
                "送信状況を確認できません。少し待ってから再確認してください。",
            );
        }
    }

    function refresh() {
        if (state.phase === "sending") return;
        stop();
        update({ phase: "checking" });
        return check(generation, Date.now() + 120_000);
    }

    async function submit(input: T) {
        if (state.phase !== "ready") return;
        const old = state.draft?.pending;
        const id =
            old && JSON.stringify(old.input) === JSON.stringify(input)
                ? old.id
                : requestId();
        const token = ++generation;
        const deadline = Date.now() + 120_000;
        update({ draft: { input, pending: { id, input } }, phase: "sending" });
        try {
            await api.post(input, id);
        } catch (error) {
            if (generation !== token) return;
            const code = isAxiosError(error)
                ? error.response?.status
                : undefined;
            if (code === 401) {
                // 認証切れの案内はRouterに任せ、再ログイン後の照会まで下書きを保持する。
                update({ phase: "unknown" });
                return;
            }
            if (code === 422) {
                update({ phase: "ready", draft: { input } });
                warn("入力内容や文字数を確認してください。");
                return;
            }
            const message =
                code === 429
                    ? "送信回数の上限に達した可能性があります。時間をおいてお試しください。"
                    : undefined;
            update({ phase: "checking" });
            await check(token, deadline, message);
            return;
        }
        if (generation === token) await check(token, deadline);
    }

    return {
        snapshot: () => state,
        subscribe: (notify: () => void) => {
            listeners.add(notify);
            return () => {
                listeners.delete(notify);
            };
        },
        edit: (input: T) => update({ draft: { ...state.draft, input } }),
        submit,
        refresh,
        stop,
    };
}
