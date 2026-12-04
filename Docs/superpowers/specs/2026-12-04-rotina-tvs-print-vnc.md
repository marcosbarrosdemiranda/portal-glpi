# Spec: TVs — print de tela via VNC na resposta da Rotina Diária

> **Status:** RASCUNHO — pendências abertas (seção 7), aguardando resolvê-las antes do SPEC GATE
> 🎯 CLASSIFY: FEAT · Effort: high · Modo: FULL
> Spec irmã: [2026-12-04-rotina-radios-print-vnc.md](2026-12-04-rotina-radios-print-vnc.md) (mesmo motor, outro grupo)
> Spec relacionada: [2026-12-04-rotina-consultapreco-ping.md](2026-12-04-rotina-consultapreco-ping.md)

## 1. Objetivo
Caixa **🖥️ TVs** no modal "Responder Chamado" do chamado recorrente
**"TVs, Radios e Consulta Preços - Rotina Diária"**, mostrando um print
recente da tela de cada PC do grupo TV, pra confirmar visualmente que estão
ligados — sem o técnico precisar abrir o VNC Viewer manualmente em cada um.

## 2. Decisão já tomada com o usuário
Mecanismo escolhido: **reaproveitar o VNC que já roda nesses PCs**, sem
instalar nenhum coletor/agente novo (opção descartada: collector tipo
Reconhecimento Facial fazendo upload periódico de print).

## 3. Como funciona hoje (confirmado no código/infra)
- A Central VNC do portal (`vnc_central.php`) e o `vnc_launch.php` só abrem o
  VNC Viewer **nativo do técnico** via protocolo customizado `gmaisvnc://` —
  **não existe nenhuma captura de frame do lado do servidor hoje**.
- `monitor_lib.php` já tem um motor de ping em lote
  (`monitor_ping_lote()`, via `proc_open`, paralelo, com fallback de porta
  TCP quando ICMP está bloqueado), chamado a cada ~30s por
  `monitor_gatilho()` dentro do loop de `wpp/worker.php`.
- Conferido via SSH no container `glpi-web` (produção, Debian 13 trixie):
  **tem** `apt-get`, `curl`, extensão PHP `gd`, extensão PHP `openssl`.
  **Não tem** `python3`, `pip3`, `nc`, nem a extensão PHP `sockets`.
  → Uma ferramenta pronta tipo `vncdotool`/`vncsnapshot` exigiria mudar a
  imagem Docker (instalar Python, rebuild) — mudança de infra persistente,
  não só código.

## 4. Abordagem técnica escolhida
Cliente VNC (protocolo RFB) **mínimo, em PHP puro**, usando só o que a
imagem já tem hoje:

1. Conexão TCP via `stream_socket_client()` — função nativa do PHP, não
   depende da extensão `sockets` (que não está instalada).
2. Handshake RFB 3.3/3.8 + "VNC Authentication" (desafio-resposta DES com
   `openssl_encrypt('des-ecb', ...)`, usando o truque de inverter os bits de
   cada byte da senha — algoritmo público do RFC 6143, o mesmo que o noVNC
   implementa em JS).
3. `FramebufferUpdateRequest` pedindo encoding **Raw** — o único encoding que
   o RFC obriga todo servidor VNC a suportar, evita depender de
   Tight/zlib/Hextile que a implementação mínima não teria.
4. Converte o buffer de pixels crus em PNG via **GD** (já instalada).
5. Timeout curto de conexão (2–3s, mesmo padrão usado no motor de ping) pra
   nunca travar quem estiver esperando.

**Risco assumido:** Raw sem compressão transfere o frame inteiro — pra uma
tela comum (ex. 1920×1080) são ~6 MB brutos por captura. Tolerável porque a
captura roda em background (seção 5), não durante a abertura do modal;
redimensionar/reduzir qualidade é um ajuste fino a fazer depois de testar
contra um equipamento real (pendência #4).

## 5. Onde a captura roda (desacoplado do request HTTP)
Não roda ao abrir o modal — atraso de vários segundos por equipamento
quebraria a experiência, ao contrário dos outros boxes que só leem algo já
calculado. Roda **em background, periodicamente**:

- Gatilho próprio, mais espaçado que o ping de rede (ex. a cada 5–10 min —
  print de TV/Rádio não precisa da mesma frequência de 30s), separado da
  rodada de ping pra não atrasar o monitoramento de rede nem o WhatsApp
  (ambos no mesmo loop de `wpp/worker.php` hoje).
- Pra cada equipamento do grupo TV: pinga primeiro (reaproveita
  `monitor_ping_lote()`); se responder, tenta a captura VNC; guarda o
  último PNG em disco (ex. `storage/tvradio_prints/<id>.png`) + timestamp +
  status (`ok` / `sem_resposta_ping` / `vnc_falhou`) numa tabela nova.
- O AJAX do modal só **lê o que já foi capturado** (rápido, sem abrir
  conexão nova na hora) — mesmo padrão dos `*_resumo_ajax.php` existentes.

## 6. Tabela nova
```sql
CREATE TABLE IF NOT EXISTS portal_tvradio_equipamentos (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    tipo            ENUM('tv','radio') NOT NULL,   -- reusada pela spec irmã (Rádios)
    loja            VARCHAR(60) NULL,               -- a confirmar formato com os dados reais
    nome            VARCHAR(80) NOT NULL,           -- rótulo do equipamento (ex. "TV Caixa 1")
    ip              VARCHAR(45) NOT NULL,
    porta_vnc       INT DEFAULT 5900,
    senha_vnc       VARCHAR(255) NULL,              -- criptografada (mesmo padrão AES do Central VNC)
    ativo           TINYINT DEFAULT 1,
    ultimo_print_em DATETIME NULL,
    ultimo_status   VARCHAR(30) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```
Povoada com os IPs que você vai mandar (pendência #2).

## 7. Mudanças por arquivo
| Arquivo | Mudança |
|---|---|
| `vnc_rfb_lib.php` (novo) | Cliente RFB mínimo: `vnc_capturar_print(string $ip, int $porta, string $senha): ?string` (retorna PNG binário ou `null`) |
| `tvradio_lib.php` (novo) | CRUD de `portal_tvradio_equipamentos`; `tvradio_capturar_grupo(string $tipo)` chamada pelo gatilho periódico; `tvradio_resumo(string $tipo)` monta texto + lista de prints pro AJAX |
| `tvradio_print_resumo_ajax.php` (novo) | Espelho de `solides_resumo_ajax.php`: devolve `{ok, texto, equipamentos:[{nome, loja, status, print_url, quando}]}`, filtrado por `?tipo=tv` |
| `monitor_lib.php` / `wpp/worker.php` | Novo gatilho periódico chamando `tvradio_capturar_grupo('tv')` (e `'radio'`, spec irmã) |
| `agenda/index.php` | Novo box `resp-tvs` (grid de miniaturas + status), mostrado quando `titulo.includes('TVs, Radios e Consulta Preços')`; resumo textual (sem as imagens) empurrado em `enviarResposta()` |

## 8. Critérios de aceite
1. Caixa aparece só no chamado "TVs, Radios e Consulta Preços - Rotina Diária".
2. Mostra, por equipamento TV cadastrado: miniatura do último print + quando
   foi tirado + status (ok / PC não respondeu ao ping / VNC não respondeu).
3. Falha de captura de 1 equipamento não derruba os outros nem quebra o modal.
4. Texto-resumo (sem as imagens) entra na resposta enviada ao GLPI.
5. Captura roda em background — nunca durante a abertura do modal.
6. Senha VNC nunca aparece em texto puro (nem na tabela, nem em log).

## 9. Pendências antes do SPEC GATE / PLAN GATE
1. **Confirmar:** esses PCs já estão cadastrados na Central VNC do portal
   (`portal_rdp_maquinas`) ou são IPs novos, nunca cadastrados no portal?
   (pergunta feita ao usuário, ainda sem resposta — muda se reaproveitamos
   senha de lá ou se a tabela nova guarda a própria senha)
2. **Receber os IPs** divididos em grupo — TV, Rádio, Consulta Preço — e
   saber se a divisão é por loja (TV/Rádio por loja) ou lista única.
3. **Confirmar a senha VNC** de cada equipamento (ou se é uma senha padrão
   única pra todos).
4. Validar a captura contra pelo menos 1 equipamento real antes de
   generalizar pro resto — servidor VNC pode usar uma config que a
   implementação mínima (Raw only, VNC Auth) não cubra (ex. autenticação
   mais nova tipo VeNCrypt/TLS, comum em versões recentes de VNC servers).
