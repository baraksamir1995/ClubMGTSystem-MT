import { NextResponse } from 'next/server';
import { resolveSuperAdmin } from '@/lib/resolve-super-admin';

const BACKEND_URL = process.env.BACKEND_URL || 'http://localhost:8080';

/**
 * Forward a super-admin request to clby-api. Keeps the backend's `code` and
 * validation `errors` so the UI can tell e.g. ALREADY_SUSPENDED apart.
 */
export async function proxySuperAdmin(path: string, init: { method?: string; body?: unknown } = {}) {
  const auth = await resolveSuperAdmin();
  if (auth.response) return auth.response;

  const res = await fetch(`${BACKEND_URL}/api/super-admin${path}`, {
    method: init.method ?? 'GET',
    headers: {
      Authorization: `Bearer ${auth.token}`,
      Accept: 'application/json',
      ...(init.body !== undefined ? { 'Content-Type': 'application/json' } : {}),
    },
    body: init.body !== undefined ? JSON.stringify(init.body) : undefined,
    cache: 'no-store',
  });
  const json = await res.json().catch(() => null);
  if (!res.ok) {
    return NextResponse.json(
      {
        error: json?.error ?? json?.message ?? 'Failed',
        ...(json?.code ? { code: json.code } : {}),
        ...(json?.errors ? { errors: json.errors } : {}),
      },
      { status: res.status },
    );
  }
  return NextResponse.json(json);
}
