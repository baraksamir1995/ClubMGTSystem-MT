import { NextRequest, NextResponse } from 'next/server';

export const dynamic = 'force-dynamic';
import { resolveGymId, laravelApi } from '@/lib/api-gym-id';
import { proxyMembershipsList } from '@/lib/members-proxy';

export async function GET(req: NextRequest) {
  return proxyMembershipsList(req, '/memberships');
}
