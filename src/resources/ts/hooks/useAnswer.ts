import axios from "axios";
import { useCallback } from "react";

import { axiosInstance } from "./axiosInstance";
import { useChakraToast } from "../utils/toastUtils";
import { Correction } from "../components/organisms/QuestionAndAnswerInput";
import type { Answer } from "../types/form";
import { clearExamDrafts, saveAnswers } from "../utils/examDrafts";
import { submissionError } from "../utils/submissionError";

export const useAnswer = () => {
    const { showServerErrorToast, showWarningToast } = useChakraToast();

    const submitAnswer = async (
        answers: Answer[],
        year: number,
        season: string,
        section: number,
    ): Promise<boolean> => {
        try {
            const response = await axiosInstance.post("/api/answer", {
                answers,
                year,
                season,
                section,
            });
            if (response.status !== 201)
                throw new Error("Unexpected answer response");
            saveAnswers(`${year}_${season}_${section}`, null);
            return true;
        } catch (error) {
            const message = submissionError(error);
            if (message) showWarningToast(message);
            return false;
        }
    };

    // 未提出（空配列）と取得失敗を区別する。
    const fetchCorrection = async (
        year: number,
        season: string,
        section: number,
    ): Promise<Correction[] | null> => {
        const { data } = await axiosInstance.get<Correction[]>(
            `/api/corrections/${year}_${season}_${section}`,
        );
        if (!Array.isArray(data) || data.some((row) => !row?.questionNumber))
            throw new Error("Invalid corrections");
        return data.length ? data : null;
    };

    const deleteSubmittedAnswer = async (
        year: number,
        season: string,
        section: number,
    ): Promise<boolean> => {
        try {
            const response = await axiosInstance.delete(
                `/api/answer/${year}-${season}-${section}`,
            );
            if (response.status !== 200)
                throw new Error("Unexpected delete response");
            clearExamDrafts(`${year}_${season}_${section}`);
            return true;
        } catch (error) {
            if (!axios.isAxiosError(error) || error.response?.status !== 401) {
                showServerErrorToast("答案の削除に失敗しました");
            }
            return false;
        }
    };

    const checkAnswerProcessingStatus = useCallback(
        async (
            year: number,
            season: string,
            section: number,
        ): Promise<"processing" | "idle" | null> => {
            try {
                const response = await axiosInstance.get<{
                    status: "processing" | "idle";
                }>(
                    `/api/answer-processing-status/${year}_${season}_${section}`,
                );
                return response.data.status;
            } catch (error) {
                // 401認証切れのときはRouterのイベントリスナーで捕捉するため、ここではトーストを表示せずnullを返す
                if (
                    axios.isAxiosError(error) &&
                    error.response?.status === 401
                ) {
                    return null;
                }
                console.error(error);
                return "idle";
            }
        },
        [],
    );

    return {
        submitAnswer,
        fetchCorrection,
        deleteSubmittedAnswer,
        checkAnswerProcessingStatus,
    };
};
