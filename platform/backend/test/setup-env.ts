// Environment for integration tests (runs before any module is imported).
process.env.NODE_ENV = 'test';
process.env.DATABASE_URL = process.env.TEST_DATABASE_URL ?? 'postgresql://postgres:postgres@localhost:5432/cowork_test?schema=public';
process.env.JWT_ACCESS_SECRET = 'test-secret-test-secret-test-secret-123';
process.env.JOBS_ENABLED = 'false';
process.env.SWAGGER_ENABLED = 'false';
process.env.THROTTLE_LIMIT = '100000';
process.env.THROTTLE_LOGIN_LIMIT = '100000';
process.env.BCRYPT_ROUNDS = '4';
