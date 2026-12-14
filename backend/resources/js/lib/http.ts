// Small JSON helpers for endpoints called outside Inertia visits (bell, language picker).
// Laravel accepts the XSRF-TOKEN cookie value in the X-XSRF-TOKEN header.

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : '';
}

async function request<T>(method: 'GET' | 'POST', url: string, body?: unknown): Promise<T> {
    const res = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(method === 'POST' ? { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrfToken() } : {}),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (!res.ok) throw new Error(`${method} ${url} failed: ${res.status}`);
    return res.status === 204 ? (undefined as T) : ((await res.json()) as T);
}

export const getJson = <T>(url: string) => request<T>('GET', url);
export const postJson = <T = void>(url: string, body?: unknown) => request<T>('POST', url, body ?? {});
