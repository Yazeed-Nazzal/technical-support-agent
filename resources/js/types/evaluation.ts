export type EvaluationCase = {
    id: string;
    name: string;
    category: string;
    input: { message: string };
    authenticated_user: { email: string; role: string };
    expected: {
        verified_facts: Record<string, unknown>;
        tools: {
            required: ToolRule[];
            optional: ToolRule[];
            forbidden: string[];
        };
        response: {
            allowed_types: string[];
            missing_fields: string[];
            must_communicate: string[];
            quality_expectations: string[];
        };
        confirmation: { required: boolean; preview_expected: boolean };
    };
};

type ToolRule = { tool: string; arguments: unknown; expected_result: unknown };
type Usage = Record<string, number | null>;

export type Trace = {
    status: string;
    provider: string | null;
    model: string | null;
    duration_ms: number | null;
    usage: Usage | null;
    usage_is_partial: boolean | null;
    error: unknown;
    user_visible_response: string | null;
    structured_response: unknown;
    tools: {
        invocation_id: string;
        name: string;
        sequence: number;
        status: string;
        duration_ms: number | null;
        arguments: unknown;
        result: unknown;
        error: unknown;
    }[];
};

export type Capture = {
    trace: Trace | null;
    public_reply: {
        type: string;
        message: string;
        missing_fields: string[];
    } | null;
    execution_errors: Record<string, string>;
};

export type CodeResult = {
    status: string;
    passed_count: number;
    failed_count: number;
    critical_violations: string[];
    unavailable_checks: string[];
    deferred_checks: Record<string, unknown>;
    checks: {
        id: string;
        status: 'passed' | 'failed' | 'unavailable';
        expected: unknown;
        actual: unknown;
        explanation: string | null;
        critical: boolean;
    }[];
};

export type JudgeResult = {
    judge_status: string;
    provider: string | null;
    model: string | null;
    duration_ms: number | null;
    usage: Usage | null;
    attempts: number;
    error: string | null;
    judgments: {
        criterion: string;
        status: 'pass' | 'fail' | 'insufficient_evidence' | 'not_applicable';
        reason: string;
        evidence: string[];
        violation: string | null;
    }[];
};
