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
import { FC, memo } from "react";
import { RiCloseLargeFill } from "react-icons/ri";
import { useQuestion, deleteDialogues } from "../../hooks/useQuestion";
import { useChakraToast } from "../../utils/toastUtils";
import { DialogueBox } from "../atoms/DialogueBox";
import { ChatLoadingSpinner } from "../molecules/ChatLoadingSpinner";

type Props = {
    examCode: string;
    questionCode: string;
    onClose: () => void;
};

export const AskToAICard: FC<Props> = memo(
    ({ questionCode, examCode, onClose }) => {
        const chat = useQuestion(examCode, questionCode);
        const message = chat.draft?.input ?? "";
        const { showServerErrorToast } = useChakraToast();

        const onClickDeleteDialogues = async () => {
            try {
                await deleteDialogues(examCode, questionCode);
                await chat.refresh();
            } catch {
                showServerErrorToast("質問履歴の削除に失敗しました");
            }
        };

        return (
            <Card px="10px" pb="10px" backgroundColor="yellow.50" mb="10px">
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
                    {chat.results.map((dialogue, index) => (
                        <DialogueBox key={index} dialogue={dialogue} />
                    ))}
                    {chat.busy ? (
                        <>
                            {chat.phase === "sending" && (
                                <DialogueBox
                                    dialogue={{
                                        role: "user",
                                        content: message,
                                    }}
                                />
                            )}
                            <ChatLoadingSpinner />
                        </>
                    ) : (
                        <>
                            {chat.phase === "checking" && (
                                <Center m="10px">
                                    <Spinner />
                                </Center>
                            )}
                            {chat.phase === "unknown" && (
                                <Box role="alert">
                                    送信状況を確認できません。
                                    <Button onClick={chat.refresh} size="sm">
                                        再確認
                                    </Button>
                                </Box>
                            )}
                            <Textarea
                                value={message}
                                onChange={(event) =>
                                    chat.edit(event.target.value)
                                }
                                placeholder="質問を入力してください"
                                maxLength={1000}
                            />
                            <Flex>
                                {chat.results.length > 0 && (
                                    <Button
                                        onClick={onClickDeleteDialogues}
                                        isDisabled={chat.phase !== "ready"}
                                        mr="10px"
                                        borderRadius="full"
                                    >
                                        履歴を削除
                                    </Button>
                                )}
                                <Button
                                    backgroundColor="#60A5FA"
                                    color="white"
                                    isDisabled={
                                        chat.phase !== "ready" ||
                                        !message.trim()
                                    }
                                    onClick={() => chat.submit(message)}
                                    ml="auto"
                                    borderRadius="100px"
                                >
                                    送信
                                </Button>
                            </Flex>
                        </>
                    )}
                </Flex>
            </Card>
        );
    },
);
