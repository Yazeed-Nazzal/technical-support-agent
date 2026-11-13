export type Ticket = {
    id: number;
    number: string;
    subject: string;
    category: string;
    status: 'open' | 'in_progress' | 'resolved' | 'closed';
    priority: 'low' | 'medium' | 'high' | 'critical';
    student: string;
    assignee: string | null;
    created_at: string | null;
    order: string | null;
    description: string;
    resolution_notes: string | null;
    resolved_at: string | null;
};
export type TicketPage = {
    data: Ticket[];
    total: number;
    current_page: number;
    last_page: number;
};
export type TicketFilters = { search: string; status: string };
