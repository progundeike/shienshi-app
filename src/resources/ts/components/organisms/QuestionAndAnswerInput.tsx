import { VStack, Button, Box, Text, Divider } from "@chakra-ui/react";
import { FC, memo, useEffect, Fragment, useMemo } from "react";
import { useForm } from "react-hook-form";
import { useAtomValue } from "jotai";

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
    questions: FetchedQuestion[];
    draft?: Answer[];
    onEdit: (answers: Answer[]) => void;
    onSubmitAnswer: (answers: Answer[]) => Promise<void>;
    checking: boolean;
    disabled: boolean;
};

export const QuestionAndAnswerInput: FC<Props> = memo((props) => {
    const { questions, draft, onEdit, onSubmitAnswer, checking, disabled } =
        props;
    const user = useAtomValue(userAtom);
    const initialAnswers = useMemo(
        () =>
            questions.map((q) => {
                const questionCode = `${q.questionNumber}_${q.subQuestionNumber}_${q.smallQuestionNumber}`;
                const saved = draft?.find(
                    (answer) => answer.questionCode === questionCode,
                );
                return {
                    questionCode,
                    content:
                        saved?.content ?? (q.type === "checkbox" ? [] : ""),
                };
            }),
        [questions, draft],
    );

    const { handleSubmit, control, watch, getValues } = useForm<{
        answers: Answer[];
    }>({
        defaultValues: { answers: initialAnswers },
    });

    useEffect(() => {
        const subscription = watch(() => onEdit(getValues("answers")));
        return () => subscription.unsubscribe();
    }, [watch, getValues, onEdit]);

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
                onSubmit={handleSubmit((data) => onSubmitAnswer(data.answers))}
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
                                isLoading={checking}
                                isDisabled={disabled}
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
