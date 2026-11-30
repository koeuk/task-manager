/**
 * URL of the other app (user app <-> admin panel).
 *
 * In production both apps are served by Laravel from one origin, so they share
 * the session through localStorage and the token stays out of the URL. Only
 * when the target is a different origin (local dev: :4200 vs :4201) is the
 * token handed over as ?token=, which the receiving app stores and strips.
 */
export function appLink(base: string, token: string | null): string {
  const target = new URL(base, window.location.href);
  if (token && target.origin !== window.location.origin) {
    target.searchParams.set('token', token);
  }
  return target.toString();
}
