import { useEffect, useMemo, useSyncExternalStore } from "react";
import { useAtomValue } from "jotai";
import { userAtom } from "../states/userAtom";
import { createAiSubmission, submissionKey } from "../utils/aiSubmission";
import { useChakraToast } from "../utils/toastUtils";
import { axiosInstance } from "./axiosInstance";

export const queryOptions = { timeout: 10_000 };

export function useAiSubmission<T, R>(
    examCode: string,
    questionCode: string | undefined,
    createApi: (
        exam: string,
        question?: string,
    ) => {
        results: () => Promise<R[]>;
        post: (input: T, requestId: string) => Promise<void>;
    },
) {
    const userId = useAtomValue(userAtom)?.id;
    const key = submissionKey(userId, examCode, questionCode);
    const { showWarningToast } = useChakraToast();

    const session = useMemo(() => {
        const path = questionCode
            ? `/api/chat-processing-status/${examCode}/${questionCode}`
            : `/api/answer-processing-status/${examCode}`;
        return createAiSubmission<T, R>(
            key,
            {
                ...createApi(examCode, questionCode),
                status: async (requestId) => {
                    const response = await axiosInstance.get(path, {
                        ...queryOptions,
                        params: { requestId },
                    });
                    return response.data;
                },
            },
            showWarningToast,
        );
    }, [key, createApi, examCode, questionCode]);

    const state = useSyncExternalStore(session.subscribe, session.snapshot);
    useEffect(() => {
        if (!userId) return;
        void session.refresh();
        const reconnect = () => {
            if (session.snapshot().phase === "unknown") void session.refresh();
        };
        window.addEventListener("online", reconnect);
        return () => {
            window.removeEventListener("online", reconnect);
            session.stop();
        };
    }, [session, userId]);

    return {
        ...state,
        key,
        edit: session.edit,
        submit: session.submit,
        refresh: session.refresh,
        busy: state.phase === "sending" || state.phase === "processing",
    };
}
