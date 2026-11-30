import type { RouteRecordRaw } from 'vue-router'

/** Contrato de `shell.ts` de cada módulo (skill frontend-spa). */
export interface ModuleShell {
  id: string
  routes: RouteRecordRaw[]
  /** Clave i18n de la entrada de menú y permiso necesario (de `/me.permissions`, nunca por rol). */
  menu?: { labelKey: string; to: string; permission?: string }[]
}
