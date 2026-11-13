export type User = {
    id: number;
    name: string;
    email: string;
    role: 'student' | 'support_agent' | 'admin';
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
};
