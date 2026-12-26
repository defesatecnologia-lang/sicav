# Privacidade e LGPD — dados dos visitantes (SICAV)

- **Última revisão:** 2026-12-22
- **Relacionado:** `docs/ROTEIRO-CORRECOES-VISITANTES.md` (Fases 1–3), achado P1-10
- **Status:** procedimento operacional — **pendente de aprovação** e de
  preenchimento dos responsáveis (ver §7)

## 1. Dados pessoais tratados

| Dado | Origem | Onde fica |
|---|---|---|
| Nome completo, CPF, placa do veículo | Cadastro na portaria | MySQL `visitorinfo` (texto plano — ver §6) |
| Telefone, e-mail, empresa, "encontrar com", tipo de visita | Cadastro na portaria | MySQL `visitorinfo` |
| Foto facial (webcam) | Captura na portaria | Arquivo em `fotos_visitantes/` (`0600`, dir `0700`) |
| Datas de entrada/saída e histórico por CPF | Registro de acesso | MySQL `visitorinfo` |
| Trilha de auditoria (criação/edição/exclusão) | Triggers do banco | MySQL `auditoria_visitantes` |
| Eventos de leitura/exportação (`AUDIT`) | Aplicação | Log do container `app` (retenção conforme §4) |

## 2. Finalidade e base legal

- **Finalidade:** controle de acesso às dependências, identificação de
  visitantes em circulação e registro histórico de visitas.
- **Base legal:** _[a confirmar pelo jurídico/Encarregado — ex.: execução de
  procedimentos, segurança patrimonial, obrigação regulamentar]_.
- Só coletar o necessário à finalidade (minimização já aplicada nos
  endpoints — ver roteiro, Fase 1).

## 3. Retenção e eliminação

- Prazo configurável: `VISITORPASS_VISITOR_RETENTION_DAYS` no `.env`
  (**0 = desligado**; ativar somente com prazo aprovado).
- Expurgo: `php scripts/purgar_visitantes.php --dry-run` (padrão, não altera
  nada) e `--apply` para executar. O expurgo apaga a foto, exclui o
  visitante e remove nome/CPF de `auditoria_visitantes`.
- Backups: retenção local de 7 dias (`BACKUP_KEEP_DAYS`) + cópia criptografada
  (GPG) fora do host; o expurgo de um registro **não** remove cópias já
  incluídas em backups dentro da retenção (documentar ao titular se aplicável).
- Enquanto a retenção estiver desligada, a eliminação ocorre apenas sob
  solicitação do titular (§5) ou por decisão formal registrada.

## 4. Quem acessa (perfis do sistema)

| Perfil | Acesso a dados de visitantes |
|---|---|
| `user` (portaria) | Cadastrar, listar ativos, buscar cadastro anterior para reutilização; visualiza apenas a **prévia reduzida** da foto (o arquivo original é restrito a supervisor/admin) |
| `supervisor` | Relatórios, detalhes, estatísticas, exportação e foto original do visitante (leitura auditada; tentativa sem sessão é registrada) |
| `admin` | Usuários, auditoria completa (leitura/exportação auditadas) |

Revisão trimestral obrigatória: contas `admin`/`supervisor` ativas e eventos
`AUDIT` de leitura/exportação (`VISITOR_DATA_EXPORT`, `AUDIT_DATA_EXPORT`,
`VISITOR_REPORT_QUERY`, `VISITOR_PHOTO_READ` com `photo_size` preview/original)
e tentativas sem sessão de foto (`VISITOR_PHOTO_ACCESS_DENIED`) em
`docker compose logs app | grep AUDIT`.
Contas sem uso no período devem ser desativadas.

## 5. Direitos do titular — procedimento

Prazo de resposta conforme a LGPD (art. 19): _[confirmar — regra: imediato
em formato simplificado ou declaração completa em até 15 dias]_.

1. **Receber o pedido** e registrar (data, canal, solicitante, direito pedido:
   confirmação/acesso, correção, eliminação/anonimização, informação sobre
   compartilhamento).
2. **Confirmar a identidade** do solicitante por canal seguro (não aceitar
   CPF isolado como prova).
3. **Localizar os dados:** supervisor usa Relatórios (busca por CPF/nome);
   o histórico completo sai de `visitorinfo` + `auditoria_visitantes`.
4. **Atender:**
   - _Acesso/correção:_ exportar/retificar pelo sistema (supervisor/admin).
   - _Eliminação/anonimização:_ executar o procedimento excepcional com
     aprovação do Encarregado — apagar o arquivo da foto, excluir a linha de
     `visitorinfo` e limpar nome/CPF de `auditoria_visitantes` (mesma
     lógica de `scripts/purgar_visitantes.php --apply`), registrando a
     solicitação no chamado.
5. **Responder ao titular** e arquivar o comprovante (sem dados pessoais
   desnecessários no chamado).

## 6. Medidas técnicas e riscos aceitos

- Em trânsito: **HTTPS terminado no container nginx** (Fase 2.2); HTTP só
  redireciona. Sem certificado real (`TLS_CERT_PEM`/`TLS_KEY_PEM`), o
  certificado é autoassinado e muda a cada recreate — distribuir o real.
- Em repouso: MySQL e fotos em texto plano no RAID dedicado; backup
  criptografado com GPG. Criptografia de coluna/LUKS: evolução (Fase 2).
- Exibição do CPF completo nas telas: **decisão registrada** do roteiro
  (conferência de documento na portaria).

## 7. Pendências de aprovação (preencher antes do go-live)

- [ ] Encarregado/DPO: nome e canal de contato: _[preencher]_
- [ ] Base legal e finalidade formal (§2): _[preencher]_
- [ ] Prazo de retenção aprovado e `VISITORPASS_VISITOR_RETENTION_DAYS`
      definido (ou aceite formal de manter desligado): _[preencher]_
- [ ] Certificado TLS real distribuído (`TLS_CERT_PEM`/`TLS_KEY_PEM`) ou
      aceite formal do autoassinado interno: _[preencher/assinar]_
- [ ] Restore de backup testado em host separado (checklist do README)

## 8. Incidente de segurança (resumo operacional)

1. Identificar escopo pelos eventos `AUDIT` (correlacionar `request_id` com
   o log do nginx) e pelo `auditoria_visitantes`.
2. Revogar sessões/desativar conta suspeita (Administração → usuários).
3. Preservar logs e acionar o Encarregado; avaliar comunicação à ANPD e aos
   titulares conforme a LGPD (art. 48) — _[fluxo detalhado a aprovar]_.
