// Punto único de las utilidades de estilo de shadcn-vue (clsx, tailwind-merge).
// Los componentes importan `cn` desde aquí, nunca las librerías directamente.
import { type ClassValue, clsx } from 'clsx'
import { twMerge } from 'tailwind-merge'

export function cn(...inputs: ClassValue[]): string {
  return twMerge(clsx(inputs))
}
