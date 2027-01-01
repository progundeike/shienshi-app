import { Box, Button } from "@chakra-ui/react";
import { FC, memo, useState } from "react";
import { AskToAICard } from "../organisms/AskToAICard";

type Props = {
    examCode: string;
    questionCode: string;
};

export const DisplayAskToAICard: FC<Props> = memo((props) => {
    const { examCode, questionCode } = props;
    const [isOpen, setIsOpen] = useState(false);
    const [isSending, setIsSending] = useState(false);

    return (
        <Box>
            {/* カードが閉じているときに表示するボタン */}
            {!isOpen && (
                <Button
                    onClick={() => setIsOpen(true)}
                    w="100%"
                    mb="20px"
                    borderRadius="100px"
                >
                    この問題についてAIに質問する
                </Button>
            )}

            {/* 送信中に閉じても、応答を受け取るまでは同じカードを残す。 */}
            {(isOpen || isSending) && (
                <Box hidden={!isOpen}>
                    <AskToAICard
                        examCode={examCode}
                        questionCode={questionCode}
                        isSending={isSending}
                        onSendingChange={setIsSending}
                        onClose={() => setIsOpen(false)}
                    />
                </Box>
            )}
        </Box>
    );
});
