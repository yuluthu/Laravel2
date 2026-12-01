export class ApiError extends Error {
    status: number;

    errors: Record<string, string>;

    constructor(status: number, errors: Record<string, string>) {
        super(String(status));
        this.status = status;
        this.errors = errors;
    }
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export async function api<T>(
    url: string,
    options: { method?: string; body?: unknown } = {},
): Promise<T> {
    const isForm = options.body instanceof FormData;
    let method = options.method ?? 'GET';
    let body: BodyInit | undefined;

    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-XSRF-TOKEN': xsrfToken(),
    };

    if (options.body === undefined) {
        body = undefined;
    } else if (isForm) {
        body = options.body;
        if (method !== 'GET' && method !== 'POST') {
            headers['X-HTTP-METHOD-OVERRIDE'] = method;
            method = 'POST';
        }
    } else {
        body = JSON.stringify(options.body);
    }

    if (!isForm) {
        headers['Content-Type'] = 'application/json';
    }

    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        cache: 'no-store',
        headers,
        body,
    });

    if (response.status === 422) {
        const data = (await response.json()) as {
            errors?: Record<string, string[] | string>;
        };
        const errors: Record<string, string> = {};

        for (const [key, messages] of Object.entries(data.errors ?? {})) {
            errors[key] = Array.isArray(messages)
                ? String(messages[0])
                : String(messages);
        }

        throw new ApiError(422, errors);
    }

    if (!response.ok) {
        throw new ApiError(response.status, {});
    }

    if (response.status === 204) {
        return undefined as T;
    }

    return (await response.json()) as T;
}
