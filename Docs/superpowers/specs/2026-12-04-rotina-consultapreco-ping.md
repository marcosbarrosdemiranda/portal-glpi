# Spec: Consulta Preço — ping no equipamento na resposta da Rotina Diária

> **Status:** RASCUNHO — pendências abertas (seção 6)
> 🎯 CLASSIFY: FEAT · Effort: high · Modo: FULL
> Spec relacionada: [2026-12-04-rotina-tvs-print-vnc.md](2026-12-04-rotina-tvs-print-vnc.md)

## 1. Objetivo
Caixa **🏷️ Consulta Preço** no modal "Responder Chamado" do chamado
**"TVs, Radios e Consulta Preços - Rotina Diária"**, mostrando se o(s)
equipamento(s) de consulta de preço estão respondendo a ping
(online/offline + última vez visto) — mesmo padrão já usado nas caixas de
"Status Banco de Dados" e "Latência pfSense".

## 2. Como funciona hoje (reaproveitado, sem mudança no motor)
`monitor_ping_lote()` em `monitor_lib.php` já faz ping em lote, em paralelo
(via `proc_open`), com fallback de porta TCP quando ICMP está bloqueado —
exatamente o mecanismo que esse ponto pede. Hoje ele só roda sobre
dispositivos cadastrados em `portal_monitor_dispositivos` (Monitor de Rede).

## 3. Duas opções de integração — a decidir com o usuário

**Opção A — cadastrar como dispositivo comum no Monitor de Rede**
(`monitor_dispositivos.php`), num grupo novo (ex. `consulta-preco`).
- ✅ Ganha de graça: histórico de quedas na Central de Alertas, possibilidade
  de alerta "sem contato"/"ligado muito tempo" se um dia quiser, sem
  escrever nenhum código de ping novo — só cadastro pela UI que já existe.
- ⚠️ Esses equipamentos passam a contar no "Total de máquinas"/dashboards do
  Monitor de Rede, mesmo sem gerar alerta WhatsApp (dá pra deixar
  `notif_whatsapp=0` neles, como qualquer tipo novo deve nascer — ver lição
  aprendida do projeto).

**Opção B — ping avulso, só pra essa caixa**
Sem cadastro no Monitor de Rede/Central de Alertas — mais isolado, mas não
aparece no dashboard de rede nem gera histórico se cair.

**Recomendação:** Opção A, por reaproveitar 100% do que já existe (ping,
histórico, alerta) e manter consistência com o resto do monitor — mas a
decisão final é sua.

## 4. Mudanças por arquivo (assumindo Opção A)
| Arquivo | Mudança |
|---|---|
| `monitor_dispositivos.php` | Cadastro do(s) IP(s) de Consulta Preço num grupo novo, pela UI já existente (sem código novo) |
| `consultapreco_resumo_ajax.php` (novo) | Lê status atual do(s) dispositivo(s) desse grupo em `portal_monitor_dispositivos`, monta o texto (mesmo padrão de `db_central_resumo_ajax.php`) |
| `agenda/index.php` | Novo box `resp-consultapreco`, mostrado quando `titulo.includes('TVs, Radios e Consulta Preços')`; push do texto em `enviarResposta()` |

Se a Opção B for escolhida, troca-se só a fonte de dados do AJAX (ping
direto via `monitor_ping_lote()` sobre uma lista fixa de IPs, sem tabela
nova) — o box e o fluxo no modal continuam os mesmos.

## 5. Critérios de aceite
1. Caixa aparece só no chamado "TVs, Radios e Consulta Preços - Rotina Diária".
2. Mostra status atual (online/offline + última vez visto) de cada
   equipamento de Consulta Preço.
3. Texto entra na resposta final enviada ao GLPI.
4. Falha ao consultar não quebra o modal (mensagem de fallback, preencher
   manualmente).

## 6. Pendências antes do SPEC GATE / PLAN GATE
1. IPs do(s) equipamento(s) de Consulta Preço (parte do lote que você vai mandar).
2. Confirmar Opção A vs Opção B de integração.
3. Confirmar se é 1 equipamento só, 1 por loja, ou mais de um por loja.
