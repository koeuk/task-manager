/**
 * Short "time ago" label for an API timestamp: "just now", "5m ago", "3h ago",
 * "12d ago", "4mo ago", "1y ago". Returns '' for a missing or unparseable value.
 *
 * Shared so every list in the app words elapsed time the same way.
 */
export function relativeTime(value: string | null | undefined): string {
  if (!value) return '';
  const then = new Date(value).getTime();
  if (isNaN(then)) return '';

  const mins = Math.floor((Date.now() - then) / 60000);
  if (mins < 1) return 'just now';
  if (mins < 60) return `${mins}m ago`;

  const hours = Math.floor(mins / 60);
  if (hours < 24) return `${hours}h ago`;

  const days = Math.floor(hours / 24);
  if (days < 30) return `${days}d ago`;

  const months = Math.floor(days / 30);
  if (months < 12) return `${months}mo ago`;

  return `${Math.floor(months / 12)}y ago`;
}
