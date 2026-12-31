import { axiosInstance } from "./axiosInstance";

import { readQuestion, saveQuestion } from "../utils/examDrafts";
import { submissionError } from "../utils/submissionError";
import { Dialogue, ErrorResponse } from "../types/form";
import { useChakraToast } from "../utils/toastUtils";

export const useQuestion = () => {
    const { showServerErrorToast, showWarningToast } = useChakraToast();

    const sendChat = async (
        examCode: string,
        questionCode: string,
        message: string,
    ): Promise<string> => {
        try {
            const response = await axiosInstance.post<
                ErrorResponse | string | null
            >("/api/chat", {
                examCode,
                questionCode,
                message,
            });

            if (
                response.status !== 200 ||
                typeof response.data !== "string" ||
                !response.data.trim() ||
                String(response.headers?.["content-type"]).includes("text/html")
            ) {
                throw new Error("Unexpected chat response");
            }
            if (readQuestion(examCode, questionCode) === message) {
                saveQuestion(examCode, questionCode, "");
            }
            return response.data;
        } catch (error) {
            const warning = submissionError(error);
            if (warning) showWarningToast(warning);
            return "";
        }
    };

    const fetchDialogues = async (examCode: string, questionCode: String) => {
        try {
            const response = await axiosInstance.get<Dialogue[]>(
                `/api/dialogues/${examCode}/${questionCode}`,
            );

            // 成功
            if (response.status === 200 && Array.isArray(response.data)) {
                return response.data;
            }

            throw new Error("Invalid dialogues");
        } catch (error) {
            showServerErrorToast("質問履歴の取得に失敗しました");
            return [];
        }
    };

    const deleteDialogues = async (examCode: string, questionCode: String) => {
        try {
            const response = await axiosInstance.delete<Dialogue[]>(
                `/api/dialogues/${examCode}/${questionCode}`,
            );
        } catch (error) {
            showServerErrorToast("質問履歴の削除に失敗しました");
        }
    };

    const checkChatProcessingStatus = async (
        examCode: string,
        questionCode: string,
    ): Promise<"processing" | "idle"> => {
        try {
            const response = await axiosInstance.get<{
                status: "processing" | "idle";
            }>(`/api/chat-processing-status/${examCode}/${questionCode}`);
            return response.data.status;
        } catch (error) {
            showServerErrorToast("処理状況の確認に失敗しました");
            console.error(error);
            return "idle";
        }
    };

    return {
        sendChat,
        fetchDialogues,
        deleteDialogues,
        checkChatProcessingStatus,
    };
};
