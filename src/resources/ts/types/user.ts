export type User = {
    id: number;
    username: string | null;
    isAdmin: boolean;
    hasTwoFactorEnabled: boolean;
};
