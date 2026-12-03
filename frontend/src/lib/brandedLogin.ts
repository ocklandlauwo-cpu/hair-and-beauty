/** The business slug of the last successful branded login, so sign-out returns to that page. */
const SLUG_KEY = 'login_business_slug'

export const GENERAL_LOGIN_PATH = '/biashara-kidigit'

export function rememberSlug(slug: string): void {
  try { localStorage.setItem(SLUG_KEY, slug) } catch { /* storage blocked: fall back to the general login */ }
}

export function forgetSlug(): void {
  try { localStorage.removeItem(SLUG_KEY) } catch { /* storage blocked: nothing remembered */ }
}

export function rememberedSlug(): string | null {
  try { return localStorage.getItem(SLUG_KEY) || null } catch { return null }
}

/** The branded login page of a business. */
export function brandedLoginPath(slug: string): string {
  return `${GENERAL_LOGIN_PATH}/${encodeURIComponent(slug)}`
}

/** Where sign-out (or an expired session) goes: the remembered business's page, else the general login. */
export function loginPath(): string {
  const slug = rememberedSlug()
  return slug ? brandedLoginPath(slug) : GENERAL_LOGIN_PATH
}
