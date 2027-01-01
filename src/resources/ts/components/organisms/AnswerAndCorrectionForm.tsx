import { FC, memo, useCallback, useEffect, useRef, useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { useAtomValue } from "jotai";
import { Box, Button } from "@chakra-ui/react";

import { useExam } from "../../hooks/useExam";
import { userAtom } from "../../states/userAtom";
import { useAnswer } from "../../hooks/useAnswer";
import { LoadingPage } from "../pages/LoadingPage";
import { Correction, QuestionAndAnswerInput } from "./QuestionAndAnswerInput";
import { DisplayCorrections } from "./DisplayCorrections";
import { CorrectionLoadingSpinner } from "../molecules/CorrectionLoadingSpinner";
import { FetchedQuestion } from "../../types/exam";
import { Answer } from "../../types/form";

type Props = {
    year: number;
    season: string;
    section: number;
};

export const AnswerAndCorrectionForm: FC<Props> = memo((props) => {
    const { year, season, section } = props;
    const user = useAtomValue(userAtom);
    const queryClient = useQueryClient();
    const correctionKey = [
        "corrections",
        year,
        season,
        section,
        user?.username,
    ];
    const { fetchQuestions, fetchPurposeAndReviewComment } = useExam();
    const [isCorrecting, setIsCorrecting] = useState(false);
    const submitting = useRef(false);
    const [submitted, setSubmitted] = useState(false);
    const { submitAnswer, checkAnswerProcessingStatus, fetchCorrection } =
        useAnswer();

    const {
        data: questions,
        isLoading: questionsLoading,
        isError: questionError,
    } = useQuery<FetchedQuestion[] | null, Error>({
        queryKey: ["questions", year, season, section],
        queryFn: async () => {
            const data = await fetchQuestions(year, season, section);
            return data;
        },
    });

    const {
        data: corrections,
        isLoading: correctionsLoading,
        isFetching: fetchingCorrections,
        isError: correctionError,
        refetch: refetchCorrections,
    } = useQuery<Correction[] | null, Error>({
        queryKey: correctionKey,
        retry: false,
        queryFn: async () => {
            const data = await fetchCorrection(year, season, section);
            return data;
        },
        enabled: Boolean(user),
    });

    // 提出直後、結果を一度も取得できていない間だけ再提出を防ぐ。
    useEffect(() => {
        if (corrections) setSubmitted(false);
    }, [corrections]);

    const {
        data: purposeAndReviewComment,
        isLoading: purposeAndReviewCommentLoading,
    } = useQuery({
        queryKey: ["purposeAndReviewComment", year, season, section],
        queryFn: async () => {
            const data = await fetchPurposeAndReviewComment(
                year,
                season,
                section,
            );

            return data;
        },
        enabled: Boolean(user),
    });

    const checkProcessingStatus = useCallback(async (): Promise<boolean> => {
        const status = await checkAnswerProcessingStatus(year, season, section);

        return status === "processing";
    }, [checkAnswerProcessingStatus, year, season, section]);

    const handleSubmitAnswer = useCallback(
        async (answers: Answer[]) => {
            if (!user || submitting.current) return;
            submitting.current = true;
            setIsCorrecting(true);
            try {
                if (await submitAnswer(answers, year, season, section)) {
                    setSubmitted(true);
                    await refetchCorrections();
                }
            } finally {
                submitting.current = false;
                setIsCorrecting(false);
            }
        },
        [user, submitAnswer, year, season, section, refetchCorrections],
    );

    useEffect(() => {
        if (!user) {
            return;
        }

        let intervalId: number | null = null;
        let cancelled = false;

        const startPolling = async () => {
            const isProcessing = await checkProcessingStatus();

            if (cancelled || !isProcessing) {
                return;
            }

            setIsCorrecting(true);

            intervalId = window.setInterval(async () => {
                const stillProcessing = await checkProcessingStatus();

                if (!stillProcessing && intervalId) {
                    window.clearInterval(intervalId);
                    intervalId = null;
                    setIsCorrecting(false);
                    refetchCorrections();
                }
            }, 5000);
        };

        void startPolling();

        return () => {
            cancelled = true;
            if (intervalId) {
                clearInterval(intervalId);
            }
        };
    }, [
        year,
        season,
        section,
        user,
        refetchCorrections,
        checkProcessingStatus,
    ]);

    // ローディング/エラー表示
    if (questionsLoading || correctionsLoading) {
        return <LoadingPage />;
    }

    if (questionError || !questions) {
        return <Box>設問を取得できませんでした</Box>;
    }

    // 添削後に表示するコンポーネント
    if (user && !isCorrecting && corrections) {
        return (
            <DisplayCorrections
                year={year}
                season={season}
                section={section}
                questions={questions}
                corrections={corrections}
                onDeleted={async () => {
                    // 削除前に開始した取得が遅れて完了しても、結果を戻さない。
                    await queryClient.cancelQueries({
                        queryKey: correctionKey,
                        exact: true,
                    });
                    queryClient.setQueryData(correctionKey, null);
                }}
                purpose={purposeAndReviewComment?.purpose ?? null}
                reviewComment={purposeAndReviewComment?.reviewComment ?? null}
            />
        );
    }

    if (user && !isCorrecting && (submitted || correctionError)) {
        return (
            <Box role="alert">
                {submitted && "答案は提出されました。"}
                添削結果を取得できませんでした。
                <Button
                    size="sm"
                    isLoading={fetchingCorrections}
                    onClick={() => void refetchCorrections()}
                >
                    再取得
                </Button>
            </Box>
        );
    }

    // 送信中もフォームを残し、保存領域を使えない場合も入力を失わないようにする。
    return (
        <>
            {isCorrecting && (
                <CorrectionLoadingSpinner
                    purpose={purposeAndReviewComment?.purpose ?? null}
                    reviewComment={
                        purposeAndReviewComment?.reviewComment ?? null
                    }
                    isPurposeAndReviewCommentLoading={
                        purposeAndReviewCommentLoading
                    }
                />
            )}
            <QuestionAndAnswerInput
                key={`${year}-${season}-${section}`}
                year={year}
                season={season}
                section={section}
                questions={questions}
                onSubmitAnswer={handleSubmitAnswer}
                isCorrecting={isCorrecting}
            />
        </>
    );
});
