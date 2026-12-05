export type GenerationStatus =
    'pending' | 'queued' | 'processing' | 'succeeded' | 'failed';

export type TokenCounts = {
    input_text: number;
    input_image: number;
    output: number;
    reasoning: number;
};

export type Generation = {
    id: string;
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
    status: GenerationStatus;
    is_final: boolean;
    retrying: boolean;
    submit_attempts: number;
    estimated_price: string;
    max_price: string;
    price: string | null;
    price_exact: string | null;
    usage: TokenCounts | null;
    image_url: string | null;
    image_expired: boolean;
    error: string | null;
    created_at: string;
    completed_at: string | null;
};

export type Estimate = {
    expected_price: string;
    max_price: string;
    balance: string;
    can_afford: boolean;
    tokens: Record<keyof TokenCounts, { expected: number; max: number }>;
};

export type Paginated<T> = {
    data: T[];
    links: {
        first: string | null;
        last: string | null;
        prev: string | null;
        next: string | null;
    };
    meta: {
        current_page: number;
        last_page: number;
        total: number;
        from: number | null;
        to: number | null;
    };
};
