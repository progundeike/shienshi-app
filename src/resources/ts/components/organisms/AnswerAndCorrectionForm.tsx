import { FC, memo } from "react";
import { useQuery } from "@tanstack/react-query";
import { useAtomValue } from "jotai";
import { Box, Button } from "@chakra-ui/react";

import { useExam } from "../../hooks/useExam";
import { userAtom } from "../../states/userAtom";
import { useAnswer } from "../../hooks/useAnswer";
import { LoadingPage } from "../pages/LoadingPage";
import { QuestionAndAnswerInput } from "./QuestionAndAnswerInput";
import { DisplayCorrections } from "./DisplayCorrections";
import { CorrectionLoadingSpinner } from "../molecules/CorrectionLoadingSpinner";
import { FetchedQuestion } from "../../types/exam";

type Props = {
    year: number;
    season: string;
    section: number;
};

export const AnswerAndCorrectionForm: FC<Props> = memo((props) => {
    const { year, season, section } = props;
    const user = useAtomValue(userAtom);
    const { fetchQuestions, fetchPurposeAndReviewComment } = useExam();
    const submission = useAnswer(year, season, section);

    const {
        data: questions,
        isLoading: questionsLoading,
        isError: questionError,
        refetch: reloadQuestions,
    } = useQuery<FetchedQuestion[] | null, Error>({
        queryKey: ["questions", year, season, section],
        queryFn: async () => {
            const data = await fetchQuestions(year, season, section);
            return data;
        },
    });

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

    // ローディング/エラー表示
    if (
        questionsLoading ||
        (user && submission.phase === "checking" && !submission.draft)
    ) {
        return <LoadingPage />;
    }

    if (questionError || !questions) {
        return (
            <Box role="alert">
                設問を取得できませんでした。
                <Button size="sm" onClick={() => void reloadQuestions()}>
                    再取得
                </Button>
            </Box>
        );
    }

    // 添削中に表示するコンポーネント
    if (submission.busy) {
        return (
            <CorrectionLoadingSpinner
                purpose={purposeAndReviewComment?.purpose ?? null}
                reviewComment={purposeAndReviewComment?.reviewComment ?? null}
                isPurposeAndReviewCommentLoading={
                    purposeAndReviewCommentLoading
                }
            />
        );
    }

    // 添削後に表示するコンポーネント
    if (user && submission.results.length && submission.phase === "ready") {
        return (
            <DisplayCorrections
                year={year}
                season={season}
                section={section}
                questions={questions}
                corrections={submission.results}
                refetchCollections={submission.refresh}
                purpose={purposeAndReviewComment?.purpose ?? null}
                reviewComment={purposeAndReviewComment?.reviewComment ?? null}
            />
        );
    }

    return (
        <>
            {user && submission.phase === "unknown" && (
                <Box role="alert" mb={3}>
                    送信状況を確認できません。
                    <Button onClick={submission.refresh} size="sm">
                        再確認
                    </Button>
                </Box>
            )}
            <QuestionAndAnswerInput
                key={submission.key}
                questions={questions}
                draft={submission.draft?.input}
                onEdit={submission.edit}
                onSubmitAnswer={submission.submit}
                checking={submission.phase === "checking"}
                disabled={submission.phase !== "ready"}
            />
        </>
    );
});
