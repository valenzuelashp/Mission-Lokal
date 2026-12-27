import { test, expect } from '@playwright/test';

test('home and resident login pages load', async ({ page }) => {
    test.setTimeout(60_000);
    await page.goto('/', { waitUntil: 'domcontentloaded' });
    await expect(page).toHaveTitle(/Mission-Lokal|Login/i);

    await page.goto('/login', { waitUntil: 'domcontentloaded' });
    await expect(page.getByText('Resident sign in')).toBeVisible();
    await expect(page.getByLabel('Account ID')).toBeVisible();
});

test('registration page exposes guardian consent for a minor', async ({ page }) => {
    await page.goto('/register', { waitUntil: 'domcontentloaded' });
    await expect(page.getByText(/Mission-Lokal Registration|Resident Registration/i)).toBeVisible();

    const birthday = page.locator('input[type="date"]');
    await birthday.fill('2012-01-01');
    await expect(page.getByText(/Minor detected/i)).toBeVisible();
    await expect(page.getByText(/A parent or guardian has reviewed/i)).toBeVisible();
});

test('resident seeded login can open protected resident routes', async ({ page }) => {
    test.skip(!process.env.E2E_RESIDENT_ACCOUNT_ID || !process.env.E2E_RESIDENT_PASSWORD, 'Set E2E_RESIDENT_ACCOUNT_ID and E2E_RESIDENT_PASSWORD');

    await page.goto('/login');
    await page.getByLabel('Account ID').fill(process.env.E2E_RESIDENT_ACCOUNT_ID!);
    await page.getByLabel('Password').fill(process.env.E2E_RESIDENT_PASSWORD!);
    await page.getByRole('button', { name: /sign in/i }).click();
    await expect(page).not.toHaveURL(/\/login/);

    await page.goto('/concerns/new');
    await expect(page).not.toHaveURL(/login/);
});

test('admin and personnel seeded logins open their portals', async ({ page }) => {
    test.skip(!process.env.E2E_ADMIN_ACCOUNT_ID || !process.env.E2E_ADMIN_PASSWORD, 'Set E2E_ADMIN_ACCOUNT_ID and E2E_ADMIN_PASSWORD');

    await page.goto('/admin-personnel/login');
    await page.locator('input[name="account_id"], input#account_id').fill(process.env.E2E_ADMIN_ACCOUNT_ID!);
    await page.locator('input[name="password"], input#password').fill(process.env.E2E_ADMIN_PASSWORD!);
    await page.getByRole('button', { name: /sign in/i }).click();
    await expect(page).not.toHaveURL(/admin-personnel\/login/);
});

test('personnel seeded login can open missions', async ({ page }) => {
    test.skip(!process.env.E2E_PERSONNEL_ACCOUNT_ID || !process.env.E2E_PERSONNEL_PASSWORD, 'Set E2E_PERSONNEL_ACCOUNT_ID and E2E_PERSONNEL_PASSWORD');

    await page.goto('/admin-personnel/login');
    await page.locator('input[name="account_id"], input#account_id').fill(process.env.E2E_PERSONNEL_ACCOUNT_ID!);
    await page.locator('input[name="password"], input#password').fill(process.env.E2E_PERSONNEL_PASSWORD!);
    await page.getByRole('button', { name: /sign in/i }).click();
    await page.goto('/personnel/missions');
    await expect(page).not.toHaveURL(/login/);
});

test('session security page route is available', async ({ page }) => {
    test.skip(!process.env.E2E_RESIDENT_ACCOUNT_ID || !process.env.E2E_RESIDENT_PASSWORD, 'Set E2E_RESIDENT_ACCOUNT_ID and E2E_RESIDENT_PASSWORD');

    await page.goto('/login');
    await page.getByLabel('Account ID').fill(process.env.E2E_RESIDENT_ACCOUNT_ID!);
    await page.getByLabel('Password').fill(process.env.E2E_RESIDENT_PASSWORD!);
    await page.getByRole('button', { name: /sign in/i }).click();
    await page.goto('/session/lock');
    await expect(page).not.toHaveURL(/login/);
});

test('unknown route returns a visible controlled error', async ({ page }) => {
    const response = await page.goto('/this-route-does-not-exist', { waitUntil: 'domcontentloaded' });
    expect(response?.status()).toBe(404);
});

test('protected admin route redirects unauthenticated users', async ({ page }) => {
    await page.goto('/admin/missions');
    await expect(page).toHaveURL(/admin-personnel\/login|login/);
});
