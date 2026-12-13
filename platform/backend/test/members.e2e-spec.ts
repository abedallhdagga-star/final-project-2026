import { TestContext, createTestApp, resetData, makeMember } from './helpers';

describe('Members', () => {
  let ctx: TestContext;
  beforeAll(async () => { ctx = await createTestApp(); });
  afterAll(async () => { await ctx.app.close(); });
  beforeEach(async () => { await resetData(ctx); });

  it('creates a member with a generated member code and normalised phone', async () => {
    const res = await ctx.api('reception').post('/members', { fullName: '  Rami Odeh ', phone: '٠٥٩٩-١٢٣ ٤٥٦', email: 'Rami@Example.com', note: 'Prefers window seat' });
    expect(res.status).toBe(201);
    expect(res.body.memberCode).toMatch(/^M-\d{6}$/);
    expect(res.body.fullName).toBe('Rami Odeh');
    expect(res.body.phone).toBe('0599123456');
    expect(res.body.email).toBe('rami@example.com');
    expect(res.body.status).toBe('ACTIVE');
    const notes = await ctx.api().get(`/members/${res.body.id}/notes`);
    expect(notes.body).toHaveLength(1);
    const audit = await ctx.prisma.auditLog.findFirst({ where: { action: 'member.create', entityId: res.body.id } });
    expect(audit).not.toBeNull();
  });

  it('refuses duplicate phone numbers and emails (case-insensitive)', async () => {
    await ctx.api().post('/members', { fullName: 'Ann', phone: '0599111222', email: 'dup@example.com' }).expect(201);
    const byPhone = await ctx.api().post('/members', { fullName: 'Bob', phone: '0599 111 222' });
    expect(byPhone.status).toBe(409);
    expect(byPhone.body.code).toBe('DUPLICATE_MEMBER');
    const byEmail = await ctx.api().post('/members', { fullName: 'Cid', phone: '0599333444', email: 'DUP@example.com' });
    expect(byEmail.status).toBe(409);
    expect(byEmail.body.details.field).toBe('email');
  });

  it('validates input with a consistent error shape', async () => {
    const res = await ctx.api().post('/members', { fullName: 'X', phone: '12', unknownField: 1 });
    expect(res.status).toBe(400);
    expect(res.body).toMatchObject({ statusCode: 400, code: 'VALIDATION_FAILED' });
    expect(res.body.requestId).toBeDefined();
  });

  it('searches by name, code and phone, and filters by status', async () => {
    const a = await makeMember(ctx, { fullName: 'Salma Haddad', phone: '0597000111' });
    await makeMember(ctx, { fullName: 'John Smith', phone: '0597000222' });
    expect((await ctx.api().get('/members?q=salma')).body.data.map((m: { id: string }) => m.id)).toEqual([a.id]);
    expect((await ctx.api().get(`/members?q=${a.memberCode}`)).body.data).toHaveLength(1);
    expect((await ctx.api().get('/members?q=000111')).body.data[0].id).toBe(a.id);
    await ctx.api().post(`/members/${a.id}/status`, { status: 'INACTIVE', reason: 'Moved abroad' }).expect(201);
    const inactive = await ctx.api().get('/members?status=INACTIVE');
    expect(inactive.body.meta.total).toBe(1);
  });

  it('updates a member and keeps uniqueness on edit', async () => {
    const a = await makeMember(ctx, { phone: '0597111111' });
    const b = await makeMember(ctx, { phone: '0597222222' });
    await ctx.api().patch(`/members/${a.id}`, { address: 'Ramallah' }).expect(200);
    const clash = await ctx.api().patch(`/members/${b.id}`, { phone: '0597111111' });
    expect(clash.status).toBe(409);
  });
});
