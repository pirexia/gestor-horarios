import type { ModuleShell } from './types'

/**
 * Módulos registrados. Vacío hasta que existan (CORE/AUTH, fase 1). El registro es A MANO hasta el paso 1.7: `make:module`
 * (0.10) solo genera la API y no toca la web. `scripts/module-rules.spec.ts` (REQ-CORE-913) exige que todo `src/modules/<m>/shell.ts`
 * figure aquí.
 */
export const moduleShells: ModuleShell[] = []
