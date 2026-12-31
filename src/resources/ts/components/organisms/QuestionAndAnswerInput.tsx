import { VStack, Button, Box, Text, Divider } from "@chakra-ui/react";
import { FC, memo, useEffect, Fragment, useMemo } from "react";
import { useForm } from "react-hook-form";
import { useAtomValue } from "jotai";

import { readAnswers, saveAnswers } from "../../utils/examDrafts";
import { userAtom } from "../../states/userAtom";
import { NeedRegister } from "../molecules/NeedRegister";
import { RadioQuestionForm } from "../molecules/RadioQuestionForm";
import { CheckboxQuestionForm } from "../molecules/CheckboxQuestionForm";
import { InputQuestionForm } from "../molecules/InputQuestionForm";
import { TextareaQuestionForm } from "../molecules/TextareaQuestionForm";
import { Answer } from "../../types/form";
import { FetchedQuestion } from "../../types/exam";

export type Correction = {
    questionNumber: number;
    subQuestionNumber: number;
    smallQuestionNumber: number;
    aiRating: string;
    aiText: string | null;
    userText: string | null;
    modelAnswer: string | null;
};

type Props = {
    year: number;
    season: string;
    section: number;
    questions: FetchedQuestion[];
    onSubmitAnswer: (answers: Answer[]) => Promise<void>;
    isCorrecting: boolean;
};

export const QuestionAndAnswerInput: FC<Props> = memo((props) => {
    const { year, season, section, questions, onSubmitAnswer, isCorrecting } =
        props;
    const user = useAtomValue(userAtom);
    const exam = `${year}_${season}_${section}`;
    const defaultAnswers = useMemo(() => {
        const saved = readAnswers(exam);
        return questions.map((q) => {
            const questionCode = `${q.questionNumber}_${q.subQuestionNumber}_${q.smallQuestionNumber}`;
            return {
                questionCode,
                content:
                    saved.find(
                        (answer) => answer?.questionCode === questionCode,
                    )?.content ?? (q.type === "checkbox" ? [] : ""),
            };
        });
    }, [exam, questions]);

    const { handleSubmit, control, watch, getValues } = useForm<{
        answers: Answer[];
    }>({
        defaultValues: { answers: defaultAnswers },
    });

    useEffect(() => {
        const subscription = watch(() =>
            saveAnswers(exam, getValues("answers")),
        );
        return () => subscription.unsubscribe();
    }, [exam, watch, getValues]);

    return (
        <>
            {!user && (
                <Box textAlign="center" m={2}>
                    <Text color="red" fontWeight="bold">
                        添削にはログインが必要です
                    </Text>
                </Box>
            )}

            <form
                hidden={isCorrecting}
                onSubmit={handleSubmit(({ answers }) =>
                    onSubmitAnswer(answers),
                )}
                autoComplete="off"
            >
                <VStack align="stretch">
                    {/* 設問をループ */}
                    {questions &&
                        questions.map((question, index) => (
                            <Fragment key={index}>
                                {question.subQuestionNumber == 1 &&
                                    question.smallQuestionNumber < 2 && (
                                        <Box>
                                            <Divider my={2} />
                                            <Text>
                                                設問{question.questionNumber}
                                            </Text>
                                        </Box>
                                    )}

                                <Box mb={1}>
                                    {/* 質問文 */}
                                    <Text whiteSpace="pre-line">
                                        {question.text}
                                    </Text>

                                    {/* 解答欄 */}
                                    {question.type === "radio" && (
                                        <RadioQuestionForm
                                            question={question}
                                            control={control}
                                            index={index}
                                        />
                                    )}

                                    {question.type === "checkbox" && (
                                        <CheckboxQuestionForm
                                            question={question}
                                            control={control}
                                            index={index}
                                        />
                                    )}

                                    {question.type === "textarea" && (
                                        <TextareaQuestionForm
                                            question={question}
                                            control={control}
                                            index={index}
                                        />
                                    )}

                                    {question.type === "input" && (
                                        <InputQuestionForm
                                            question={question}
                                            control={control}
                                            index={index}
                                        />
                                    )}
                                </Box>
                            </Fragment>
                        ))}

                    <Box textAlign="center" mt={5}>
                        {user ? (
                            <Button
                                type="submit"
                                backgroundColor="green.200"
                                borderRadius="full"
                                w="80%"
                                isLoading={isCorrecting}
                                isDisabled={isCorrecting}
                            >
                                答え合わせ
                            </Button>
                        ) : (
                            <NeedRegister />
                        )}
                    </Box>
                </VStack>
            </form>
        </>
    );
});
