# Checklist de deploy — correções de segurança dos visitantes

Fases commitadas em `fix/dev-development` (aguardando push/PR para `main`):

| Commit | Conteúdo |
|---|---|
| `f31fa6d` | Fase 1 — rate limit/auditoria de leitura, logs sem query string, foto CSPRNG/0600, erro de duplicidade genérico, `mbstring` |
| `b4b8bce` | Fase 2.1 — `scripts/purgar_visitantes.php` dry-run (desligado) |
| `6fdf89c` | Fase 2 — foto reencodada (sem EXIF), diretório `0700`, export com filtros e teto |
| `17e7053` | Fase 3 — `docs/PRIVACIDADE-LGPD.md` |
| `b8e572c` | Fase 2.2 — TLS no container nginx |
| `8b8e155` | Fase 2.7 — grants mínimos do MySQL por papel |

## 0. Antes de tudo

- [ ] Backup completo executado e **restore testado** (`scripts/backup.sh`).
- [ ] Branch promovida para `main` pelo fluxo normal (PR) e imagens GHCR
      publicadas pelo CD (checks verdes). **Não** houve push automático.

## 1. `.env` do servidor (antes do deploy — o compose/preflight falham sem isto)

```bash
# Senha nova e exclusiva do usuario de migracao (DDL):
printf 'VISITORPASS_DB_MIGRATION_PASS=%s\n' "$(openssl rand -hex 24)" >> .env

# Portas: HTTPS na 443; HTTP (redirect) na 80. Ajuste se o host ja os usa.
TLS_PORT=443
NGINX_PORT=80

# Certificado TLS real (recomendado): PEMs com \n escapados, uma linha cada.
# TLS_CERT_PEM=-----BEGIN CERTIFICATE-----\n...\n-----END CERTIFICATE-----
# TLS_KEY_PEM=-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----
chmod 600 .env
```

Sem os PEMs, o nginx gera um autoassinado **a cada recreate** (aviso no
navegador; aceitável só em rede isolada com aceite registrado).

## 2. Grants em instalação EXISTENTE (o init script só roda em datadir novo)

Como root no MySQL (`docker compose exec db mysql -u root -p`), substituindo
`<senha-migracao>` pelo valor do `.env` (escapar `'`):

```sql
CREATE USER 'migracao'@'%' IDENTIFIED BY '<senha-migracao>';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, TRIGGER
  ON visitorpass.* TO 'migracao'@'%';
REVOKE ALL PRIVILEGES ON visitorpass.* FROM 'vpuser'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON visitorpass.* TO 'vpuser'@'%';
FLUSH PRIVILEGES;
SHOW GRANTS FOR 'vpuser'@'%';   -- esperado: apenas SELECT/INSERT/UPDATE/DELETE
```

## 3. Permissões das fotos legadas no host

```bash
sudo find /mnt/sstv-sicav/fotos -type d -exec chmod 700 {} +
sudo find /mnt/sstv-sicav/fotos -type f -exec chmod 600 {} +
sudo chown -R 1000:1000 /mnt/sstv-sicav/fotos
```

## 4. Deploy (mudou nginx + MySQL: usar --with-infra)

```bash
./scripts/preflight.sh                  # deve aprovar TLS_PORT e a nova senha
./scripts/deploy_sicav.sh --with-infra  # ou --dev para build local completo
```

A retenção permanece **desligada** (`VISITORPASS_VISITOR_RETENTION_DAYS=0`):
o expurgo só roda quando o prazo for aprovado (Fase 3).

## 5. Smoke pós-deploy

- [ ] `https://<host>/` responde 200 na tela de login; `http://<host>/`
      redireciona para HTTPS (301).
- [ ] Login do admin (trocar a senha temporária), cadastro de visitante
      teste e duplicidade ("visitante ativo" sem nome/ID).
- [ ] Como supervisor: relatório e exportação; conferir
      `docker compose logs app | grep VISITOR_DATA_EXPORT`.
- [ ] `docker compose logs nginx` sem query string (`?page=...` não aparece).
- [ ] Backup manual (`./scripts/backup.sh`) concluído.

## 6. Rollback

- Só código: `git revert` dos commits acima + redeploy.
- Grants: enquanto o `vpuser` mantiver DDL (antes do passo 2), remover
  `VISITORPASS_DB_MIGRATION_PASS` do `.env` volta a migração para o `vpuser`.
  Depois do `REVOKE`, o rollback exige recriar os grants antigos como root.
- TLS: voltar `TLS_PORT`/`NGINX_PORT` aos valores anteriores exige revert
  do commit `b8e572c` (a imagem nova só escuta HTTPS).
