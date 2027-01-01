import {
    Card,
    Box,
    Flex,
    IconButton,
    Textarea,
    Button,
    Spinner,
    Center,
} from "@chakra-ui/react";
import { FC, memo, useState, useEffect, useCallback } from "react";
import { readQuestion, saveQuestion } from "../../utils/examDrafts";
import { RiCloseLargeFill } from "react-icons/ri";
import { useQuestion } from "../../hooks/useQuestion";
import { Dialogue } from "../../types/form";
import { DialogueBox } from "../atoms/DialogueBox";
import { ChatLoadingSpinner } from "../molecules/ChatLoadingSpinner";

type Props = {
    examCode: string;
    questionCode: string;
    isSending: boolean;
    onSendingChange: (sending: boolean) => void;
    onClose: () => void;
};

export const AskToAICard: FC<Props> = memo((props) => {
    const { questionCode, examCode, isSending, onSendingChange, onClose } =
        props;
    const [isAwaitingChatResponse, setIsAwaitingChatResponse] = useState(false);

    const [isLoading, setIsLoading] = useState(false);
    const {
        sendChat,
        fetchDialogues,
        deleteDialogues,
        checkChatProcessingStatus,
    } = useQuestion();
    const [dialogues, setDialogues] = useState<Dialogue[]>([]);
    const [message, setMessage] = useState(() =>
        readQuestion(examCode, questionCode),
    );

    const onClickDeleteDialogues = async () => {
        try {
            await deleteDialogues(examCode, questionCode);
            setDialogues([]);
        } catch (error) {
            console.error(error);
        }
    };

    const onSubmit = async () => {
        if (!message.trim() || isSending) return;
        onSendingChange(true);
        try {
            const response = await sendChat(examCode, questionCode, message);
            if (!response) return;

            setDialogues((previous) => [
                ...previous,
                { role: "user", content: message },
                { role: "assistant", content: response },
            ]);
            setMessage("");
        } finally {
            onSendingChange(false);
        }
    };

    useEffect(() => {
        setIsLoading(true);

        fetchDialogues(examCode, questionCode)
            .then((data) => {
                if (data) {
                    setDialogues(data);
                }
            })
            .finally(() => {
                setIsLoading(false);
            });
    }, [examCode, questionCode]);

    const checkProcessingStatus = useCallback(async (): Promise<boolean> => {
        try {
            const status = await checkChatProcessingStatus(
                examCode,
                questionCode,
            );

            if (status === "processing") {
                setIsAwaitingChatResponse(true);
                return true;
            }

            setIsAwaitingChatResponse(false);
            return false;
        } catch (error) {
            console.error(error);
            setIsAwaitingChatResponse(false);
            return false;
        }
    }, [checkChatProcessingStatus, examCode, questionCode]);

    // 初回のprocessing状態の確認とポーリング
    useEffect(() => {
        let intervalId: number | null = null;
        let cancelled = false;

        const startPolling = async () => {
            const isProcessing = await checkProcessingStatus();

            if (cancelled || !isProcessing) {
                return;
            }

            intervalId = window.setInterval(async () => {
                const stillProcessing = await checkProcessingStatus();

                if (!stillProcessing && intervalId) {
                    window.clearInterval(intervalId);
                    intervalId = null;
                    fetchDialogues(examCode, questionCode).then((data) => {
                        if (data) {
                            setDialogues(data);
                        }
                    });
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
    }, [examCode, questionCode]);

    return (
        <Card px="10px" pb="10px" backgroundColor="yellow.50" mb="10px">
            <Box>
                <Flex direction="column" gap="5px">
                    <Box ml="auto">
                        <IconButton
                            aria-label="Close"
                            icon={<RiCloseLargeFill />}
                            onClick={onClose}
                            borderRadius="100px"
                            bg="transparent"
                        />
                    </Box>

                    {/* 会話履歴を表示する */}
                    {isLoading ? (
                        <Center m="20px">
                            <Spinner size="xl" />
                        </Center>
                    ) : (
                        <>
                            {dialogues.map((dialogue, index) => (
                                <DialogueBox key={index} dialogue={dialogue} />
                            ))}
                            {isSending && (
                                <DialogueBox
                                    dialogue={{
                                        role: "user",
                                        content: message,
                                    }}
                                />
                            )}
                            {isSending || isAwaitingChatResponse ? (
                                <ChatLoadingSpinner />
                            ) : (
                                <>
                                    <Textarea
                                        value={message}
                                        onChange={(event) => {
                                            const value = event.target.value;
                                            setMessage(value);
                                            saveQuestion(
                                                examCode,
                                                questionCode,
                                                value,
                                            );
                                        }}
                                        placeholder="質問を入力してください"
                                    />

                                    <Flex>
                                        {dialogues.length > 0 && (
                                            <Button
                                                onClick={onClickDeleteDialogues}
                                                mr="10px"
                                                borderRadius="full"
                                            >
                                                履歴を削除
                                            </Button>
                                        )}

                                        <Button
                                            backgroundColor="#60A5FA"
                                            color="white"
                                            onClick={onSubmit}
                                            isDisabled={!message.trim()}
                                            ml="auto"
                                            borderRadius="100px"
                                        >
                                            送信
                                        </Button>
                                    </Flex>
                                </>
                            )}
                        </>
                    )}
                </Flex>
            </Box>
        </Card>
    );
});
