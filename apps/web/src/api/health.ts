import { apiFetch } from './client'

export interface Health {
  status: string
}

export function getHealth(): Promise<Health> {
  return apiFetch<Health>('/health')
}
