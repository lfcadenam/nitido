import { Pipe, PipeTransform } from '@angular/core';

/**
 * Formatea una hora en formato 24h (ej. '14:30', '09:00:00') o un rango de horas
 * (ej. '14:30 - 15:30') a formato de 12 horas con AM/PM (ej. '2:30 PM', '9:00 AM').
 * Es idempotente si la entrada ya incluye AM/PM.
 */
export function formatTime12h(value?: string | null): string {
  if (!value) return '';
  const trimmed = String(value).trim();
  if (!trimmed) return '';

  // Manejar rangos como "14:00 - 15:30" o "14:00 – 15:30"
  const rangeMatch = trimmed.match(/^(.+?)\s*([-–—])\s*(.+)$/);
  if (rangeMatch && !/\d{4}-\d{2}-\d{2}/.test(trimmed)) {
    const left = formatSingleTime12h(rangeMatch[1].trim());
    const right = formatSingleTime12h(rangeMatch[3].trim());
    return `${left} ${rangeMatch[2]} ${right}`;
  }

  return formatSingleTime12h(trimmed);
}

function formatSingleTime12h(raw: string): string {
  if (!raw) return '';
  if (/\b(am|pm)\b/i.test(raw)) {
    return raw.replace(/\b(am|pm)\b/i, (m) => m.toUpperCase());
  }

  const parts = raw.split(':');
  if (parts.length < 2) return raw;

  const h = parseInt(parts[0], 10);
  const m = parseInt(parts[1], 10);
  if (isNaN(h) || isNaN(m) || h < 0 || h > 23 || m < 0 || m > 59) return raw;

  const period = h >= 12 ? 'PM' : 'AM';
  const h12 = h % 12 || 12;
  return `${h12}:${String(m).padStart(2, '0')} ${period}`;
}

@Pipe({
  name: 'time12h',
  standalone: true,
})
export class Time12hPipe implements PipeTransform {
  transform(value?: string | null): string {
    return formatTime12h(value);
  }
}
