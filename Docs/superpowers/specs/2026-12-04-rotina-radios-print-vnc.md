# Spec: Rádios — print de tela via VNC na resposta da Rotina Diária

> **Status:** RASCUNHO — depende da spec irmã, mesmas pendências
> 🎯 CLASSIFY: FEAT · Effort: high · Modo: FULL
> Spec irmã (motor completo): [2026-12-04-rotina-tvs-print-vnc.md](2026-12-04-rotina-tvs-print-vnc.md)

## 1. Objetivo
Caixa **📻 Rádios** no mesmo modal "Responder Chamado" do chamado
**"TVs, Radios e Consulta Preços - Rotina Diária"**: miniatura do último
print + status de cada PC do grupo Rádio, mesmo princípio do item TVs.

## 2. O que é 100% reaproveitado da spec de TVs
Nenhum motor novo — é o **mesmo** mecanismo, só filtrado pelo outro grupo:
- `vnc_rfb_lib.php` (cliente RFB mínimo em PHP puro) — sem mudança.
- Tabela `portal_tvradio_equipamentos`, coluna `tipo='radio'` em vez de `'tv'`
  (tabela já nasce com a coluna `tipo` pensando nas duas specs).
- `tvradio_lib.php` — mesmas funções (`tvradio_capturar_grupo('radio')`,
  `tvradio_resumo('radio')`), já parametrizadas por tipo na spec de TVs.
- Gatilho periódico de captura — mesmo loop, só itera os dois tipos.
- `tvradio_print_resumo_ajax.php` — mesmo endpoint, parâmetro `?tipo=radio`.

## 3. O que é específico desta spec
- Novo box `resp-radios` em `agenda/index.php`, mesmo padrão visual do box
  de TVs, logo abaixo dele.
- Bloco de resumo textual do grupo Rádio entra **separado** do bloco de TVs
  na resposta final (`enviarResposta()`), na ordem TVs → Rádios → Consulta
  Preço (ordem visual dos 3 pontos no card original).

## 4. Mudanças por arquivo
| Arquivo | Mudança |
|---|---|
| `agenda/index.php` | Box `resp-radios` (mesmo HTML/JS do `resp-tvs`, outro `id`/rótulo); fetch em `?tipo=radio`; push do texto em `enviarResposta()` |

(Todo o resto — tabela, cliente RFB, worker, AJAX — já sai pronto para os
dois tipos na implementação da spec de TVs; aqui só se liga o `tipo='radio'`.)

## 5. Critérios de aceite
1. Caixa aparece só no chamado "TVs, Radios e Consulta Preços - Rotina Diária",
   junto com (mas visualmente separada d)a caixa de TVs.
2. Mostra, por equipamento Rádio cadastrado: miniatura do último print +
   quando foi tirado + status (ok / sem resposta ao ping / VNC falhou).
3. Falha de 1 equipamento não derruba os outros nem quebra o modal.
4. Texto-resumo do grupo Rádio entra na resposta final, separado do de TVs.
5. Senha VNC nunca aparece em texto puro.

## 6. Pendências
As mesmas da spec de TVs (é o mesmo lote de IPs/credenciais, só separado por
`tipo`): confirmação de cadastro prévio na Central VNC, recebimento dos
IPs/grupos, senha(s) VNC, e validação contra equipamento real.
