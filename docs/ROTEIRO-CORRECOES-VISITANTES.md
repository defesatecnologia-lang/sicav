# Roteiro de correções — segurança dos dados dos visitantes (SICAV)

- **Criado:** 2026-12-22
- **Origem:** verificação de segurança dos dados dos visitantes (P1-10 em
  `docs/ACHADOS-PRODUCAO.md`; ver também o histórico de segurança do `README.md`)
- **Branch de trabalho:** `fix/dev-development` (promove para `main` por PR)

## Decisões registradas

| Tema | Decisão | Justificativa |
|---|---|---|
| Prazo de retenção/expurgo LGPD | **Configurável e desligado por padrão** (`VISITORPASS_VISITOR_RETENTION_DAYS=0`) | Depende de base legal/jurídico; nenhum prazo é aplicado sem definição formal |
| Exibição do CPF nas telas | **Manter CPF completo** | Recepção confere o documento na tela; risco aceito e registrado aqui — revisitar se o perfil `user` perder a necessidade de conferir |
| Primeira leva | **Quick wins sem mudança de infraestrutura** | TLS e expurgo ativo ficam para fases seguintes, com decisão própria |

## Fase 1 — Quick wins no código (esta rodada)

| # | Item | Onde | Status |
|---|---|---|---|
| 1.1 | Erro de duplicidade sem nome/ID do visitante ativo (oráculo de enumeração de CPF/placa) | `api/api_cadastro_visitante.php`, `public/assets/js/main.js` | Implementado |
| 1.2 | Modal de conflito escapa nome/valor (injeção via nome cadastrado no HTML do SweetAlert) | `public/assets/js/main.js` (`showActiveVisitorModal`) | Implementado |
| 1.3 | `reactivate_visitor`: exige termo ≥ 3 caracteres, `LIMIT 50`, rate limit 30/min (antes: termo vazio devolvia a base inteira) | `api/reactivate_visitor.php` | Implementado |
| 1.4 | Rate limit 60/min nos GETs `api_detalhes`, `api_relatorios`, `api_estatisticas`, `get_active_visitors` | `api/*.php` | Implementado |
| 1.5 | Auditoria de leitura/exportação (`AUDIT`): detalhes, relatório (sem o termo buscado), busca de reutilização, export de visitantes e de auditoria | `api/api_detalhes.php`, `api/api_relatorios.php`, `api/reactivate_visitor.php`, `api/api_export.php`, `api/exportar_auditoria.php` | Implementado |
| 1.6 | Logs sem query string (CPF/placa buscados não vão para log do nginx nem para o `route` do evento `AUDIT`) | `deploy/nginx/default.conf`, `inc/log_event.php`, `inc/api_bootstrap.php` | Implementado |
| 1.7 | Foto: nome com `random_bytes` (96 bits) em vez de `uniqid()`, arquivo `0600`, limite de dimensões de pixel, `Cache-Control: private, no-store` + `nosniff` ao servir | `inc/foto_helpers.php`, `api/get_photo.php` | Implementado |
| 1.8 | **Bug encontrado no smoke:** login falhava no Docker com `mb_substr()` indefinido — a imagem não instalava a extensão `mbstring` | `Dockerfile` | Implementado |
| 1.9 | Foto só é gravada **depois** das checagens de duplicidade (tentativa rejeitada deixava foto órfã no disco e nos backups) | `api/api_cadastro_visitante.php` | Implementado |

### Critérios de aceite da Fase 1
- [x] `php vendor/bin/phpunit` verde
- [x] `node --check` nos JS alterados
- [x] Smoke com a stack no ar (diretórios temporários): login, cadastro, duplicado genérico, `get_active_visitors`, `reactivate_visitor?q=ab` → `[]`, foto com `no-store` e permissão `600`, log do nginx sem query string

## Fase 2 — Retenção, trânsito e repouso (requer decisão/ambiente)

| # | Item | Observação |
|---|---|---|
| 2.1 | Job de retenção `scripts/purgar_visitantes.php` em **dry-run por padrão**: lê `VISITORPASS_VISITOR_RETENTION_DAYS` (0 = desligado); com `--apply` e prazo > 0, apaga a foto (via `resolverFotoSegura()`), exclui o visitante e remove nome/CPF de `auditoria_visitantes` (inclusive o registro do trigger de DELETE) | **Script implementado e validado no smoke, desligado.** Só ativar com prazo e base legal definidos; agendar via timer systemd ao lado de `visitantes-backup.timer` |
| 2.2 | Terminação TLS **no container nginx**: `listen 443 ssl`, HTTP (porta 80) só redireciona; cookie volta a ser `__Host-SID` com `Secure` + HSTS. Certificado real via `TLS_CERT_PEM`/`TLS_KEY_PEM`; sem eles, autoassinado descartável por boot | **Implementado.** Em produção definir `TLS_PORT=443` e distribuir certificado real (o autoassinado muda a cada recreate e gera aviso no navegador) |
| 2.3 | Permissões no host: `fotos/` `0700` (dono 1000) e conferência dos arquivos legados | **Código:** diretório criado `0700` e arquivos `0600`. **No servidor:** `chmod 700 /mnt/sstv-sicav/fotos` + `chmod 600` nos arquivos existentes |
| 2.4 | Reencodar a foto no upload (GD) para remover EXIF/metadados | **Implementado:** JPEG/PNG/GIF reencodados no servidor; GIF animado vira quadro estático (webcam usa JPEG) |
| 2.5 | Filtros e teto em `api_relatorios` e `api_export`; exportação cifrada ou com senha | **Implementado (filtros/teto):** `api_export` aplica os filtros da tela, teto de 10 mil registros (`X-Export-Truncated`), auditoria com `has_date_filter`/`truncated`. Paginação server-side da tabela e export cifrado ficam como evolução |
| 2.6 | Reavaliar máscara de CPF (Fase 1 manteve completo por decisão) e campos de `get_active_visitors`/`reactivate_visitor` para o perfil `user` | Minimização por perfil |
| 2.7 | Privilégios mínimos da conta do app no MySQL (sem DDL em runtime; migração com usuário separado) | **Implementado:** `docker/mysql-init/01-grants.sh` (datadir novo) restringe `vpuser` a DML e cria `migracao` com DDL; `migrate.php` usa o usuário de migração. **Instalação existente:** o script de init não roda de novo — aplicar como root: criar `migracao` com a senha de `VISITORPASS_DB_MIGRATION_PASS`, `GRANT SELECT,INSERT,UPDATE,DELETE,CREATE,DROP,ALTER,INDEX,REFERENCES,TRIGGER ON visitorpass.*`, `REVOKE ALL PRIVILEGES ON visitorpass.* FROM vpuser; GRANT SELECT,INSERT,UPDATE,DELETE ...`, definir a variável no `.env` e redeployar. Conferir com `SHOW GRANTS FOR 'vpuser'@'%';` |
| 2.8 | MFA/SSO para `admin`/`supervisor` (MFA TOTP foi removido em 2026-08-20) | Quem exporta a base depende só de senha |

## Fase 3 — Processo (LGPD)

Ver [`docs/PRIVACIDADE-LGPD.md`](PRIVACIDADE-LGPD.md) (implementado; aguarda
aprovação/preenchimento dos responsáveis).

- [x] Política de retenção e base legal **documentadas** (aprovação pendente — fecha o P1-10 quando assinada).
- [x] Procedimento de atendimento ao titular: acesso, correção e eliminação/anonimização, com prazo e responsável (a preencher).
- [x] Revisão trimestral de contas `admin`/`supervisor` e dos eventos `AUDIT` de leitura/exportação (Fase 1) — periodicidade no documento.
- [ ] Restore de backup testado em host separado (já previsto no checklist de go-live do `README.md`).
- [x] Registro de decisão formal sobre HTTP em rede interna — modelo no documento (§7), aguarda aceite/assinatura enquanto a Fase 2.2 não é feita.
