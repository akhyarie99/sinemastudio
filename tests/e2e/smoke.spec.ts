import { expect, test } from '@playwright/test';

test.describe('T20 & Smoke E2E', () => {
    test('login page renders Google OAuth CTA cleanly', async ({ page }) => {
        await page.goto('/');
        await expect(page.getByText('Studio Produksi')).toBeVisible();
        await expect(page.getByRole('link', { name: /Google/i })).toBeVisible();
    });
});
