<?php

return [
    // Nombres de los roles de sistema (`roles.name_key`, PLAN-IMPLEMENTACION §5.2; REQ-PERM-002).
    'system' => [
        'admin_organizacion' => 'Administrador da organização',
        'rrhh' => 'RH / People',
        'admin_branch' => 'Administrador de branch',
        'gestor_equipo' => 'Gestor de equipa',
        'coordinador_guardias' => 'Coordenador de prevenções',
        'empleado' => 'Colaborador',
        'auditor_dpo' => 'Auditor / DPO',
        'visualizador' => 'Visualizador',
    ],
    'console' => [
        'lock_busy' => 'Já está em curso outra execução da sincronização de modelos. Nada foi escrito: aguarde que termine e repita.',
        'invalid_template_grant' => 'O modelo «:role» concede a permissão «:permission» com o âmbito «:scope», que esta não admite. Nada foi escrito em nenhuma organização.',
        'platform_unavailable' => 'A ligação de plataforma não tem a função prevista (horarios_platform com BYPASSRLS): listar organizações devolveria zero linhas sem aviso. Verifique as credenciais no processo que executa o comando. Nada foi escrito.',
        'organization_failed' => 'Falhou a sincronização da organização com o ID interno :id (:error). As suas alterações foram revertidas; as restantes organizações continuam.',
        'system_roles_missing' => 'Faltam funções de sistema (:roles) à organização com o ID interno :id. Foram sincronizadas as existentes; este comando não cria funções.',
        'summary' => 'Modelos de função: :synced organizações sincronizadas, :skipped omitidas pelo seu estado, :failed com erro e :incomplete sem todas as funções de sistema. Concessões: :added adicionadas, :changed alteradas e :removed removidas.',
    ],
];
