# Fluxo de branches, PRs e releases

Este documento define o fluxo oficial do repositório. O objetivo é manter
`main` sempre pronta para produção, concentrar as mudanças em uma única branch
de integração e registrar cada versão com uma tag. A publicação das imagens
não atualiza o servidor: o deploy continua manual.

## Branches permanentes

| Branch | Papel |
|--------|-------|
| `main` | Código validado e em produção. É a **única** origem de deploy. Recebe mudanças apenas por pull request. |
| `fix/dev-development` | Branch de integração para correções e melhorias. Recebe PRs das branches de trabalho e é promovida para `main` após validação. |

## Branches temporárias

Crie uma branch curta a partir de `fix/dev-development` para cada trabalho:

- `fix/<assunto>` — correções
- `feat/<assunto>` — novas funcionalidades
- `chore/<assunto>` — manutenção, dependências e infraestrutura
- `docs/<assunto>` — documentação

Depois do merge, a branch temporária é excluída. O GitHub está configurado com
**Delete branch on merge**, então a exclusão é automática para PRs.

## Fluxo de uma mudança

```text
fix/<assunto> ──PR──▶ fix/dev-development ──PR──▶ main
                                                  ├─▶ tag + Release automáticas
                                                  ├─▶ imagens GHCR após CI verde
                                                  └─▶ deploy manual
```

1. Atualize a branch de integração:

   ```bash
   git switch fix/dev-development
   git pull --ff-only origin fix/dev-development
   ```

2. Crie a branch de trabalho:

   ```bash
   git switch -c fix/descricao-curta
   ```

3. Faça commits, envie a branch e abra PR **para `fix/dev-development`**:

   ```bash
   git push -u origin fix/descricao-curta
   gh pr create --base fix/dev-development --fill
   ```

4. Após revisão e CI verde, faça o merge. A branch temporária é excluída.

5. Quando todos os jobs do workflow `Infra` passarem em
   `fix/dev-development`, o workflow cria (ou mantém) automaticamente um PR para
   `main`. Quando não houver PR existente, ele pode ser aberto manualmente:

   ```bash
   gh pr create --base main --head fix/dev-development --fill
   ```

6. O merge em `main` exige os checks obrigatórios configurados na proteção da
   branch. Não faça push direto em `main`.

## Deploy em produção

Após o merge em `main`, o CD (`.github/workflows/deploy.yml`) publica no GHCR —
mas somente depois que `Tests`, `Infra` e `Security scanning` terminarem verdes
no mesmo commit (o job "gate" confere os três antes de publicar):

- `ghcr.io/defesatecnologia-lang/sicav-app:<sha>` e `:latest` — qualquer mudança
  de código;
- `ghcr.io/defesatecnologia-lang/sicav-nginx:<sha>` e `:latest` — só quando
  `docker/nginx.Dockerfile` muda;
- `ghcr.io/defesatecnologia-lang/sicav-mysql:<sha>` e `:latest` — só quando
  `docker/mysql.Dockerfile` muda.

A publicação é idempotente por commit (tag `<sha>` já existente é pulada) e
pode ser forçada para as três imagens via `workflow_dispatch` com
`force_all: true`.

Não existe deploy automático no servidor. A equipe acessa o servidor e executa:

```bash
cd /opt/sistema-visitantes
./scripts/deploy_sicav.sh                 # rotina: atualiza somente o app
./scripts/deploy_sicav.sh --with-infra    # primeira subida ou mudança em nginx/MySQL
```

O script usa `:latest` por padrão. Para usar uma versão exata, defina no `.env`
do servidor `SICAV_APP_IMAGE`, `SICAV_NGINX_IMAGE` e `SICAV_DB_IMAGE` com as tags
publicadas pelo workflow. A forma mais simples é atualizar para `:latest`.

## Versionamento e tags

Cada merge em `main` recebe automaticamente uma tag anotada no formato
**SemVer**: `vMAJOR.MINOR.PATCH`.

| Mudança | Incremento | Exemplo |
|---------|------------|---------|
| Correção compatível | patch | `v1.0.0` → `v1.0.1` |
| Nova funcionalidade compatível | minor | `v1.0.1` → `v1.1.0` |
| Mudança incompatível | major | `v1.1.0` → `v2.0.0` |

O workflow `tag.yml` incrementa patch por padrão; labels `minor` ou `major` no
PR alteram o incremento. Ele também publica a Release do GitHub. O deploy
continua manual, via `scripts/deploy_sicav.sh`, que busca a tag antes de subir
o app para exibi-la no rodapé.

Para criar uma tag manualmente em casos excepcionais:

```bash
./scripts/release.sh          # patch
./scripts/release.sh minor    # funcionalidade nova
./scripts/release.sh major    # mudança incompatível
./scripts/release.sh 1.2.3    # versão explícita
```

O script valida que você está na `main`, que a árvore está limpa e que o commit
local é igual a `origin/main`. Em seguida cria a tag anotada e a envia para o
GitHub. O workflow `.github/workflows/release.yml` cobre tags enviadas
manualmente; tags automáticas são publicadas por `tag.yml`.

Para listar as versões publicadas:

```bash
git fetch --tags
git tag -n
```

## Regras resumidas

- `main` = branch de produção; deploy manual somente a partir dela.
- `fix/dev-development` = integração; todo trabalho passa por ela.
- Branches de trabalho são temporárias e excluídas após o merge.
- Toda promoção para `main` é feita por pull request.
- Cada merge em `main` recebe uma tag `vX.Y.Z`; o deploy do servidor permanece manual.
