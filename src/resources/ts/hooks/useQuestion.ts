import type { Dialogue } from "../types/form";
import { axiosInstance } from "./axiosInstance";
import { queryOptions, useAiSubmission } from "./useAiSubmission";

function questionApi(examCode: string, questionCode?: string) {
    return {
        async post(message: string, requestId: string) {
            await axiosInstance.post(
                "/api/chat",
                {
                    examCode,
                    questionCode,
                    message,
                    requestId,
                },
                { timeout: 100_000 },
            );
        },
        async results() {
            const { data } = await axiosInstance.get<Dialogue[]>(
                `/api/dialogues/${examCode}/${questionCode}`,
                queryOptions,
            );
            if (
                !Array.isArray(data) ||
                data.some((row) => typeof row?.content !== "string")
            ) {
                throw new Error("Invalid dialogues");
            }
            return data;
        },
    };
}

export const useQuestion = (exam: string, question: string) =>
    useAiSubmission(exam, question, questionApi);

export const deleteDialogues = (exam: string, question: string) =>
    axiosInstance.delete(`/api/dialogues/${exam}/${question}`, queryOptions);
