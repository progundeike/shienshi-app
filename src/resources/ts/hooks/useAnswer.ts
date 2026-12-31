import type { Correction } from "../components/organisms/QuestionAndAnswerInput";
import type { Answer } from "../types/form";
import { axiosInstance } from "./axiosInstance";
import { queryOptions, useAiSubmission } from "./useAiSubmission";

function answerApi(exam: string) {
    const [year, season, section] = exam.split("_");
    return {
        async post(answers: Answer[], requestId: string) {
            await axiosInstance.post(
                "/api/answer",
                {
                    answers,
                    year: Number(year),
                    season,
                    section: Number(section),
                    requestId,
                },
                { timeout: 100_000 },
            );
        },
        async results() {
            const { data } = await axiosInstance.get<Correction[]>(
                `/api/corrections/${exam}`,
                queryOptions,
            );
            if (
                !Array.isArray(data) ||
                data.some((row) => !row?.questionNumber)
            ) {
                throw new Error("Invalid corrections");
            }
            return data;
        },
    };
}

export const useAnswer = (year: number, season: string, section: number) =>
    useAiSubmission(`${year}_${season}_${section}`, undefined, answerApi);

export const deleteSubmittedAnswer = (
    year: number,
    season: string,
    section: number,
) =>
    axiosInstance.delete(
        `/api/answer/${year}-${season}-${section}`,
        queryOptions,
    );
