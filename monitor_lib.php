<?php
/**
 * monitor_lib.php — Monitor de rede próprio do portal (substitui o The Dude).
 *
 * Etapa 3: o monitor manda na Central de Alertas (monitor_espelhar_estado a cada
 * rodada). Ping falhou -> testa as portas 5900/445 antes de contar falha.
 *
 * Etapa 2: motor de ping em paralelo, MODO SOMBRA — grava status/latência/quedas
 * curtas só nas tabelas do monitor; ainda não mexe em portal_dude_estado nem alerta.
 *
 * Etapa 1: QUAIS equipamentos monitorar — vêm do inventário (computadores do
 * GLPI por categoria do portal, balanças, pfSense, servidores MGV) + cadastro
 * manual pra exceção. Cada equipamento tem a chave "Monitorar"; cada grupo
 * (categoria) tem intervalo, tolerância e aviso de queda curta próprios.
 * Ainda não pinga nada (etapa 2) nem alerta (etapa 3).
 *
 * Roteiro: Docs/superpowers/specs/2026-09-25-monitor-rede-portal-design.md
 *
 * Funções puras: sem HTML de página, sem session_start, sem header().
 * Cria as tabelas ao ser incluído (padrão do portal).
 */

require_once __DIR__ . '/agenda/db.php';
require_once __DIR__ . '/entidade_alias.php'; // apelido_entidade()
require_once __DIR__ . '/inventario_lib.php'; // inv_pc_cats()
require_once __DIR__ . '/wpp/db.php';        // wpp_cfg_get()/wpp_cfg_set() — heartbeat da rodada

const MONITOR_REDE_SERVIDOR = '192.168.1.'; // LAN do servidor do portal — mesma preferência do inventario_pc.php

/** Padrões sugeridos por grupo (roteiro, seção 1e). Editáveis na tela depois. */
const MONITOR_GRUPOS_PADRAO = [
    // grupo            => [nome, intervalo_seg, falhas_para_cair, sucessos_para_voltar, queda_curta, monitorar_novos]
    'pdvs'              => ['PDVs',                30, 8, 2, 'na_hora',  1],
    'firewalls'         => ['Firewalls (pfSense)', 30, 2, 2, 'na_hora',  1],
    'maquinas-virtuais' => ['Servidores / VMs',    30, 2, 2, 'na_hora',  0],
    'balancas'          => ['Balanças',           120, 3, 2, 'registro', 1],
    'servidores-mgv'    => ['Servidores MGV',      60, 3, 2, 'registro', 0],
    'pcs-retaguarda'    => ['PCs Retaguarda',      60, 3, 2, 'registro', 0],
    'notebooks'         => ['Notebooks',           60, 3, 2, 'registro', 0],
    'tvs'               => ['TVs',                 60, 3, 2, 'registro', 0],
    'radios-pc'         => ['Rádios',              60, 3, 2, 'registro', 0],
];

// cria as tabelas ao incluir (padrão do portal)
(function () {
    global $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS portal_monitor_grupos (
        grupo                VARCHAR(40) PRIMARY KEY,
        nome                 VARCHAR(80) NOT NULL,
        monitorar_novos      TINYINT(1) NOT NULL DEFAULT 0,
        intervalo_seg        INT NOT NULL DEFAULT 60,
        falhas_para_cair     INT NOT NULL DEFAULT 3,
        sucessos_para_voltar INT NOT NULL DEFAULT 2,
        queda_curta          ENUM('registro','resumo_diario','na_hora') NOT NULL DEFAULT 'registro',
        atualizado_em        TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // nome/ip/loja/grupo são cópia do inventário, atualizada a cada sincronização
    // (manuais: preenchidos na tela). A chave "monitorar" e o ip_fixo são do portal
    // e nunca são sobrescritos pela sincronização. status..latencia_ms = etapa 2.
    $pdo->exec("CREATE TABLE IF NOT EXISTS portal_monitor_dispositivos (
        id                INT AUTO_INCREMENT PRIMARY KEY,
        origem            ENUM('glpi','balanca','pfsense','mgv','manual') NOT NULL,
        origem_id         INT NULL,
        nome              VARCHAR(120) NOT NULL,
        ip                VARCHAR(45) NULL,
        ips               VARCHAR(255) NULL,
        loja              VARCHAR(60) NOT NULL DEFAULT '',
        grupo             VARCHAR(40) NOT NULL,
        duplicado_de      VARCHAR(120) NULL,
        removido_em       DATETIME NULL,
        monitorar         TINYINT(1) NOT NULL DEFAULT 0,
        ip_fixo           VARCHAR(45) NULL,
        porta_tcp         INT NULL,
        status            ENUM('up','down','desconhecido') NOT NULL DEFAULT 'desconhecido',
        status_desde      DATETIME NULL,
        falhas_seguidas   INT NOT NULL DEFAULT 0,
        sucessos_seguidos INT NOT NULL DEFAULT 0,
        ultimo_ping       DATETIME NULL,
        latencia_ms       DECIMAL(8,2) NULL,
        falha_desde       DATETIME NULL,
        ip_respondeu      VARCHAR(45) NULL,
        criado_em         DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_origem (origem, origem_id),
        INDEX idx_grupo (grupo)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // migração leve — lista de IPs candidatos (acrescentada depois do 1º deploy)
    $cols = array_column($pdo->query("SHOW COLUMNS FROM portal_monitor_dispositivos")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    if (!in_array('ips', $cols, true)) {
        $pdo->exec("ALTER TABLE portal_monitor_dispositivos ADD COLUMN ips VARCHAR(255) NULL AFTER ip");
    }
    // etapa 2: início da sequência de falhas atual + qual IP respondeu por último
    if (!in_array('falha_desde', $cols, true)) {
        $pdo->exec("ALTER TABLE portal_monitor_dispositivos
            ADD COLUMN falha_desde DATETIME NULL AFTER latencia_ms,
            ADD COLUMN ip_respondeu VARCHAR(45) NULL AFTER falha_desde");
    }
    // etapa 3b: pacotes por rodada (grupo) — VPN manda 3 e só falha se os 3 se perderem
    $colsG = array_column($pdo->query("SHOW COLUMNS FROM portal_monitor_grupos")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    if (!in_array('pacotes', $colsG, true)) {
        $pdo->exec("ALTER TABLE portal_monitor_grupos ADD COLUMN pacotes INT NOT NULL DEFAULT 1 AFTER sucessos_para_voltar");
    }

    // quedas curtas (ficou fora menos que a tolerância e voltou — ex.: PDV reiniciando)
    $pdo->exec("CREATE TABLE IF NOT EXISTS portal_monitor_quedas_curtas (
        id             INT AUTO_INCREMENT PRIMARY KEY,
        dispositivo_id INT NOT NULL,
        inicio         DATETIME NOT NULL,
        fim            DATETIME NOT NULL,
        falhas         INT NOT NULL,
        INDEX idx_disp (dispositivo_id, inicio),
        INDEX idx_inicio (inicio)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $ins = $pdo->prepare("INSERT IGNORE INTO portal_monitor_grupos
        (grupo, nome, intervalo_seg, falhas_para_cair, sucessos_para_voltar, queda_curta, monitorar_novos)
        VALUES (?,?,?,?,?,?,?)");
    foreach (MONITOR_GRUPOS_PADRAO as $g => [$nome, $int, $f, $s, $q, $novos]) {
        $ins->execute([$g, $nome, $int, $f, $s, $q, $novos]);
    }
})();

/* ───────────────────────────── Regras puras ───────────────────────────── */

/** IP de rede local utilizável pra ping (mesmos descartes do inventario_pc.php). */
function monitor_ip_descartar(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return true;
    [$a, $b, $c] = array_map('intval', explode('.', $ip));
    if ($a === 127 || $a === 0) return true;
    if ($a === 169 && $b === 254) return true;              // APIPA
    if ($a === 100 && $b >= 64 && $b <= 127) return true;   // Tailscale / CGNAT
    if ($a === 172 && $b >= 16 && $b <= 31) return true;    // Docker
    if ($a === 192 && $b === 168 && $c === 56) return true; // VirtualBox
    return false;
}

/**
 * Escolhe 1 IP entre as placas do computador: Ethernet antes de WiFi; no
 * mesmo tipo, a rede do servidor do portal primeiro.
 * @param array $candidatos lista de [ip, instantiation_type]
 */
function monitor_escolher_ip(array $candidatos): ?string
{
    return monitor_escolher_ips($candidatos)[0] ?? null;
}

/**
 * Até 4 IPs candidatos, na ordem de preferência, sem repetir. O GLPI guarda
 * IPs antigos da mesma placa (DHCP mudou) — o monitor pinga todos e considera
 * ligado se qualquer um responder, igual o inventario_pc.php já faz.
 * @return string[]
 */
function monitor_escolher_ips(array $candidatos): array
{
    $rank = ['NetworkPortEthernet' => 0, 'NetworkPortWifi' => 1];
    $ok = [];
    foreach ($candidatos as $i => [$ip, $tipo]) {
        $ip = trim((string) $ip);
        if (monitor_ip_descartar($ip)) continue;
        $ok[] = [$ip, $rank[$tipo] ?? 2, str_starts_with($ip, MONITOR_REDE_SERVIDOR) ? 0 : 1, $i];
    }
    usort($ok, fn($x, $y) => [$x[1], $x[2], $x[3]] <=> [$y[1], $y[2], $y[3]]);
    return array_slice(array_values(array_unique(array_column($ok, 0))), 0, 4);
}

/** "Loja 001" / "MGV Loja 003" / "loja 10" -> "Lj 001" (formato da Central). Sem número: como veio. */
function monitor_loja_curta(string $loja): string
{
    $loja = trim($loja);
    if (preg_match('/\b(?:lj|loja)\s*0*(\d{1,3})\b/i', $loja, $m)) {
        return 'Lj ' . str_pad($m[1], 3, '0', STR_PAD_LEFT);
    }
    return $loja;
}

/**
 * Mesmo IP em vários itens (registros antigos no GLPI): vale o de inventário
 * mais recente; os outros recebem duplicado_de = nome de quem vale.
 * Itens sem IP não entram na comparação.
 */
function monitor_resolver_ip_duplicado(array $itens): array
{
    $vencedor = []; // ip => índice
    foreach ($itens as $i => $it) {
        $itens[$i]['duplicado_de'] = null;
        $ip = $it['ip'] ?? null;
        if ($ip === null || $ip === '') continue;
        if (!isset($vencedor[$ip])) { $vencedor[$ip] = $i; continue; }
        $atual = $itens[$vencedor[$ip]];
        if ((string) ($it['ultimo_inv'] ?? '') > (string) ($atual['ultimo_inv'] ?? '')) $vencedor[$ip] = $i;
    }
    foreach ($itens as $i => $it) {
        $ip = $it['ip'] ?? null;
        if ($ip === null || $ip === '' || $vencedor[$ip] === $i) continue;
        $itens[$i]['duplicado_de'] = $itens[$vencedor[$ip]]['nome'];
    }
    return $itens;
}

function monitor_ip_valido(string $ip): bool
{
    return (bool) filter_var(trim($ip), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
}

/** Aplica limites aos parâmetros editados na tela (campos ausentes ficam com o padrão). */
function monitor_grupo_normalizar(array $p): array
{
    $int = fn($k, $def, $min, $max) => max($min, min($max, (int) ($p[$k] ?? $def)));
    $q = (string) ($p['queda_curta'] ?? 'registro');
    return [
        'intervalo_seg'        => $int('intervalo_seg', 60, 30, 21600),
        'falhas_para_cair'     => $int('falhas_para_cair', 3, 1, 60),
        'sucessos_para_voltar' => $int('sucessos_para_voltar', 2, 1, 10),
        'pacotes'              => $int('pacotes', 1, 1, 5),
        'queda_curta'        => in_array($q, ['registro', 'resumo_diario', 'na_hora'], true) ? $q : 'registro',
        'monitorar_novos'      => !empty($p['monitorar_novos']) ? 1 : 0,
    ];
}

/* ───────────────────────────── Grupos ───────────────────────────── */

function monitor_grupos_listar(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM portal_monitor_grupos ORDER BY nome")->fetchAll(PDO::FETCH_ASSOC);
}

function monitor_grupo(PDO $pdo, string $grupo): ?array
{
    $st = $pdo->prepare("SELECT * FROM portal_monitor_grupos WHERE grupo = ?");
    $st->execute([$grupo]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Cria ou atualiza; campos não enviados mantêm o valor atual (ou o padrão, se o grupo é novo). */
function monitor_grupo_salvar(PDO $pdo, string $grupo, string $nome, array $params): void
{
    $atual = monitor_grupo($pdo, $grupo) ?? [];
    $n = monitor_grupo_normalizar(array_merge($atual, $params));
    $pdo->prepare("INSERT INTO portal_monitor_grupos
            (grupo, nome, monitorar_novos, intervalo_seg, falhas_para_cair, sucessos_para_voltar, pacotes, queda_curta)
        VALUES (?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE nome = VALUES(nome), monitorar_novos = VALUES(monitorar_novos),
            intervalo_seg = VALUES(intervalo_seg), falhas_para_cair = VALUES(falhas_para_cair),
            sucessos_para_voltar = VALUES(sucessos_para_voltar), pacotes = VALUES(pacotes), queda_curta = VALUES(queda_curta)")
        ->execute([$grupo, $nome !== '' ? $nome : $grupo, $n['monitorar_novos'], $n['intervalo_seg'],
                   $n['falhas_para_cair'], $n['sucessos_para_voltar'], $n['pacotes'], $n['queda_curta']]);
}

/** Grupo que apareceu no inventário (categoria nova criada no admin) e ainda não tem config. */
function monitor_grupo_garantir(PDO $pdo, string $grupo, string $nome): void
{
    if (monitor_grupo($pdo, $grupo) === null) monitor_grupo_salvar($pdo, $grupo, $nome, []);
}

function monitor_grupo_set_monitorar_todos(PDO $pdo, string $grupo, bool $ligar): void
{
    // IP duplicado nunca liga em massa — continua desligado até alguém resolver
    $pdo->prepare("UPDATE portal_monitor_dispositivos SET monitorar = ?
                   WHERE grupo = ? AND (duplicado_de IS NULL OR ? = 0)")
        ->execute([$ligar ? 1 : 0, $grupo, $ligar ? 1 : 0]);
}

/* ───────────────────────────── Fontes do inventário ───────────────────────────── */

/**
 * Lista única de equipamentos vindos do inventário.
 * @return array cada item: origem, origem_id, nome, ip, ips (candidatos, separados por vírgula), loja, grupo, grupo_nome, ultimo_inv, duplicado_de
 */
function monitor_fontes_inventario(PDO $pdo): array
{
    $itens = [];
    $cats = inv_pc_cats();

    // 1) Computadores do GLPI (fora baixados e "ignorados" = containers Docker do agente)
    $pcs = $pdo->query("
        SELECT c.id, c.name, c.last_inventory_update, e.completename AS entidade,
               COALESCE(pc.categoria, 'pcs-retaguarda') AS categoria
        FROM glpi_computers c
        LEFT JOIN glpi_entities e ON e.id = c.entities_id
        LEFT JOIN portal_inv_pc_cat pc ON pc.computer_id = c.id
        LEFT JOIN portal_inv_baixas bx ON bx.itemtype = 'Computer' AND bx.items_id = c.id
        WHERE c.is_deleted = 0 AND c.is_template = 0 AND bx.id IS NULL
          AND COALESCE(pc.categoria, '') <> '__ignorado__'
    ")->fetchAll(PDO::FETCH_ASSOC);

    $ipsPorPc = [];
    foreach ($pdo->query("
        SELECT np.items_id AS cid, np.instantiation_type AS tipo, ia.name AS ip
        FROM glpi_networkports np
        JOIN glpi_networknames nn ON nn.itemtype = 'NetworkPort' AND nn.items_id = np.id
        JOIN glpi_ipaddresses ia  ON ia.itemtype = 'NetworkName' AND ia.items_id = nn.id
        WHERE np.itemtype = 'Computer' AND ia.name LIKE '%.%'
          AND np.instantiation_type IN ('NetworkPortEthernet','NetworkPortWifi')
    ", PDO::FETCH_ASSOC) as $r) {
        $ipsPorPc[(int) $r['cid']][] = [$r['ip'], $r['tipo']];
    }

    foreach ($pcs as $c) {
        $ips = monitor_escolher_ips($ipsPorPc[(int) $c['id']] ?? []);
        $itens[] = [
            'origem'     => 'glpi',
            'origem_id'  => (int) $c['id'],
            'nome'       => (string) $c['name'],
            'ip'         => $ips[0] ?? null,
            'ips'        => $ips ? implode(',', $ips) : null,
            'loja'       => monitor_loja_curta(apelido_entidade((string) $c['entidade'])),
            'grupo'      => (string) $c['categoria'],
            'grupo_nome' => $cats[$c['categoria']] ?? (string) $c['categoria'],
            'ultimo_inv' => $c['last_inventory_update'],
        ];
    }

    // 2) Balanças — loja: campo próprio ou, se vazio, a do servidor MGV da balança
    foreach ($pdo->query("
        SELECT b.id, b.identificacao, b.departamento, b.ip, b.loja, s.nome AS servidor
        FROM portal_balancas b LEFT JOIN portal_servidores_mgv s ON s.id = b.servidor_id
    ", PDO::FETCH_ASSOC) as $b) {
        $nome = trim('Balança ' . $b['identificacao'] . ' ' . ($b['departamento'] ?? ''));
        $itens[] = [
            'origem' => 'balanca', 'origem_id' => (int) $b['id'], 'nome' => $nome,
            'ip' => monitor_ip_valido((string) $b['ip']) ? trim((string) $b['ip']) : null,
            'loja' => monitor_loja_curta(trim((string) $b['loja']) !== '' ? (string) $b['loja'] : (string) $b['servidor']),
            'grupo' => 'balancas', 'grupo_nome' => 'Balanças', 'ultimo_inv' => null,
        ];
    }

    // 3) pfSense das lojas (só os ativos)
    foreach ($pdo->query("SELECT id, loja, ip FROM portal_pfsense_lojas WHERE ativo = 1", PDO::FETCH_ASSOC) as $f) {
        $itens[] = [
            'origem' => 'pfsense', 'origem_id' => (int) $f['id'], 'nome' => 'pfSense ' . monitor_loja_curta((string) $f['loja']),
            'ip' => monitor_ip_valido((string) $f['ip']) ? trim((string) $f['ip']) : null,
            'loja' => monitor_loja_curta((string) $f['loja']),
            'grupo' => 'firewalls', 'grupo_nome' => 'Firewalls (pfSense)', 'ultimo_inv' => null,
        ];
    }

    // 4) Servidores MGV
    foreach ($pdo->query("SELECT id, nome, ip FROM portal_servidores_mgv", PDO::FETCH_ASSOC) as $s) {
        $itens[] = [
            'origem' => 'mgv', 'origem_id' => (int) $s['id'], 'nome' => (string) $s['nome'],
            'ip' => monitor_ip_valido((string) $s['ip']) ? trim((string) $s['ip']) : null,
            'loja' => monitor_loja_curta((string) $s['nome']),
            'grupo' => 'servidores-mgv', 'grupo_nome' => 'Servidores MGV', 'ultimo_inv' => null,
        ];
    }

    // fontes com 1 IP só: a lista de candidatos é o próprio IP
    foreach ($itens as &$it) $it['ips'] ??= $it['ip'];
    unset($it);

    return monitor_resolver_ip_duplicado($itens);
}

/**
 * Grava/atualiza a cópia do inventário. Item novo entra com o padrão do
 * grupo (monitorar_novos); IP duplicado entra desligado. A chave "monitorar"
 * e o ip_fixo de quem já existe nunca são sobrescritos. Quem sumiu do
 * inventário ganha removido_em (e volta a NULL se reaparecer).
 *
 * @param array|null $itens null = lê de monitor_fontes_inventario()
 * @return array ['novos' => int, 'total' => int]
 */
function monitor_sincronizar(PDO $pdo, ?array $itens = null): array
{
    $itens ??= monitor_fontes_inventario($pdo);

    $novosPorGrupo = [];
    foreach ($itens as $it) {
        if (!isset($novosPorGrupo[$it['grupo']])) {
            monitor_grupo_garantir($pdo, $it['grupo'], (string) ($it['grupo_nome'] ?? $it['grupo']));
            $novosPorGrupo[$it['grupo']] = (int) (monitor_grupo($pdo, $it['grupo'])['monitorar_novos'] ?? 0);
        }
    }

    $ins = $pdo->prepare("INSERT INTO portal_monitor_dispositivos
            (origem, origem_id, nome, ip, ips, loja, grupo, duplicado_de, monitorar)
        VALUES (?,?,?,?,?,?,?,?,?)
        ON DUPLICATE KEY UPDATE nome = VALUES(nome), ip = VALUES(ip), ips = VALUES(ips), loja = VALUES(loja),
            grupo = VALUES(grupo), duplicado_de = VALUES(duplicado_de), removido_em = NULL");
    $novos = 0;
    $vistos = [];
    foreach ($itens as $it) {
        $monitorar = $it['duplicado_de'] === null ? $novosPorGrupo[$it['grupo']] : 0;
        $ins->execute([$it['origem'], $it['origem_id'], $it['nome'], $it['ip'], $it['ips'] ?? $it['ip'], $it['loja'],
                       $it['grupo'], $it['duplicado_de'], $monitorar]);
        if ($ins->rowCount() === 1) $novos++; // 1 = inseriu, 2 = atualizou, 0 = igual
        $vistos[$it['origem'] . ':' . $it['origem_id']] = true;
    }

    // marca quem saiu do inventário — só quando a lista veio completa do banco
    // (chamada com lista parcial, como nos testes, não pode "remover" o resto)
    if (func_num_args() < 2) {
        foreach ($pdo->query("SELECT id, origem, origem_id FROM portal_monitor_dispositivos
                              WHERE origem <> 'manual' AND removido_em IS NULL", PDO::FETCH_ASSOC) as $r) {
            if (!isset($vistos[$r['origem'] . ':' . $r['origem_id']])) {
                $pdo->prepare("UPDATE portal_monitor_dispositivos SET removido_em = NOW() WHERE id = ?")->execute([$r['id']]);
            }
        }
    }
    return ['novos' => $novos, 'total' => count($itens)];
}

/* ───────────────────────────── Dispositivos ───────────────────────────── */

function monitor_dispositivo(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare("SELECT * FROM portal_monitor_dispositivos WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Pela origem do inventário (ex.: 'glpi' + id do computador) — usado pela chave na tela do inventário. */
function monitor_dispositivo_por_origem(PDO $pdo, string $origem, int $origemId): ?array
{
    $st = $pdo->prepare("SELECT d.*, COALESCE(d.ip_fixo, d.ip) AS ip_efetivo, g.nome AS grupo_nome
                         FROM portal_monitor_dispositivos d
                         LEFT JOIN portal_monitor_grupos g ON g.grupo = d.grupo
                         WHERE d.origem = ? AND d.origem_id = ?");
    $st->execute([$origem, $origemId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Tudo (menos removidos do inventário), com o IP efetivo (ip_fixo vence). */
function monitor_listar(PDO $pdo): array
{
    // quedas_24h = reinícios/quedas curtas nas últimas 24h.
    // Até 2026-10-11 havia aqui um subselect "dude_status" (modo sombra: comparar
    // o ping do monitor contra o que o Dude dizia desse IP, via portal_dude_estado).
    // Removido porque portal_dude_estado.tipo='device' hoje só é escrito pelo
    // próprio monitor_espelhar_estado() — a comparação tinha virado o monitor
    // contra uma cópia de si mesmo, não contra uma fonte externa.
    return $pdo->query("
        SELECT d.*, COALESCE(d.ip_fixo, d.ip) AS ip_efetivo, g.nome AS grupo_nome,
               (SELECT COUNT(*) FROM portal_monitor_quedas_curtas q
                 WHERE q.dispositivo_id = d.id AND q.inicio >= NOW() - INTERVAL 24 HOUR) AS quedas_24h
        FROM portal_monitor_dispositivos d
        LEFT JOIN portal_monitor_grupos g ON g.grupo = d.grupo
        WHERE d.removido_em IS NULL
        ORDER BY g.nome, d.loja, d.nome
    ")->fetchAll(PDO::FETCH_ASSOC);
}

/** Resumo da última rodada pro topo da tela. */
function monitor_resumo_rodada(): array
{
    return [
        'ultima' => wpp_cfg_get('monitor_ultima_rodada', ''),
        'ms'     => (int) wpp_cfg_get('monitor_rodada_ms', '0'),
        'qtd'    => (int) wpp_cfg_get('monitor_rodada_qtd', '0'),
    ];
}

/** Quedas curtas de 1 equipamento (mais recentes primeiro). */
function monitor_quedas_curtas(PDO $pdo, int $dispositivoId, int $limite = 20): array
{
    $st = $pdo->prepare("SELECT inicio, fim, falhas, TIMESTAMPDIFF(SECOND, inicio, fim) AS segundos
                         FROM portal_monitor_quedas_curtas WHERE dispositivo_id = ?
                         ORDER BY inicio DESC LIMIT " . max(1, min(200, $limite)));
    $st->execute([$dispositivoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Retorna status do monitor para uma lista de IPs.
 * Usado pelas telas de inventário (PDVs, Balanças…) para substituir o ping
 * sob demanda por estado já calculado pelo worker.
 *
 * @param  array $ips  Lista de IPs (string)
 * @return array  ip => ['monitorar'=>bool, 'status'=>'up'|'down'|'desconhecido',
 *                       'status_desde'=>string|null, 'quedas_24h'=>int, 'latencia_ms'=>float|null]
 *                      IPs não encontrados no banco ficam ausentes do retorno.
 */
function monitor_status_por_ips(PDO $pdo, array $ips): array
{
    if (empty($ips)) return [];

    $placeholders = implode(',', array_fill(0, count($ips), '?'));
    $st = $pdo->prepare("
        SELECT COALESCE(ip_fixo, ip) AS ip_efetivo,
               monitorar, status, status_desde, latencia_ms,
               (SELECT COUNT(*) FROM portal_monitor_quedas_curtas q
                 WHERE q.dispositivo_id = d.id AND q.inicio >= NOW() - INTERVAL 24 HOUR) AS quedas_24h
        FROM portal_monitor_dispositivos d
        WHERE removido_em IS NULL
          AND (COALESCE(ip_fixo, ip) IN ($placeholders)
               OR FIND_IN_SET('placeholder_never', ips))
    ");
    // A query acima usa COALESCE(ip_fixo,ip); refazemos com FIND_IN_SET para ips secundários também
    // Abordagem mais simples: buscar tudo e filtrar pelo conjunto de IPs em PHP
    $st = $pdo->query("
        SELECT COALESCE(ip_fixo, ip) AS ip_efetivo, ips,
               monitorar, status, status_desde, latencia_ms,
               (SELECT COUNT(*) FROM portal_monitor_quedas_curtas q
                 WHERE q.dispositivo_id = d.id AND q.inicio >= NOW() - INTERVAL 24 HOUR) AS quedas_24h
        FROM portal_monitor_dispositivos d
        WHERE (removido_em IS NULL OR removido_em = '')
    ");
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    $ipSet = array_flip($ips); // busca O(1)
    $resultado = [];
    foreach ($rows as $row) {
        $candidatos = array_filter(
            array_map('trim', array_merge([$row['ip_efetivo']], explode(',', $row['ips'] ?? '')))
        );
        foreach ($candidatos as $c) {
            if (isset($ipSet[$c]) && !isset($resultado[$c])) {
                $resultado[$c] = [
                    'monitorar'    => (bool) $row['monitorar'],
                    'status'       => $row['status'],
                    'status_desde' => $row['status_desde'],
                    'quedas_24h'   => (int) $row['quedas_24h'],
                    'latencia_ms'  => $row['latencia_ms'] !== null ? (float) $row['latencia_ms'] : null,
                ];
            }
        }
    }
    return $resultado;
}

function monitor_set_monitorar(PDO $pdo, int $id, bool $ligar): void
{
    $pdo->prepare("UPDATE portal_monitor_dispositivos SET monitorar = ? WHERE id = ?")->execute([$ligar ? 1 : 0, $id]);
}

/** '' limpa (volta a usar o IP do inventário). */
function monitor_set_ip_fixo(PDO $pdo, int $id, string $ip): void
{
    $ip = trim($ip);
    if ($ip !== '' && !monitor_ip_valido($ip)) throw new \InvalidArgumentException('IP inválido');
    $pdo->prepare("UPDATE portal_monitor_dispositivos SET ip_fixo = ? WHERE id = ?")->execute([$ip !== '' ? $ip : null, $id]);
}

/** Equipamento que bloqueia ping (ICMP): testa só essa porta TCP. 0/'' limpa (volta ao ping). */
function monitor_set_porta_tcp(PDO $pdo, int $id, int $porta): void
{
    if ($porta < 0 || $porta > 65535) throw new \InvalidArgumentException('porta inválida');
    $pdo->prepare("UPDATE portal_monitor_dispositivos SET porta_tcp = ? WHERE id = ?")->execute([$porta ?: null, $id]);
}

/** Equipamento fora do inventário (switch, link, NAS...). Entra com o padrão do grupo. */
function monitor_manual_criar(PDO $pdo, string $nome, string $ip, string $loja, string $grupo): int
{
    $nome = trim($nome);
    if ($nome === '') throw new \InvalidArgumentException('nome obrigatório');
    if (!monitor_ip_valido($ip)) throw new \InvalidArgumentException('IP inválido');
    $g = monitor_grupo($pdo, $grupo);
    if ($g === null) throw new \InvalidArgumentException('grupo inexistente');

    $pdo->prepare("INSERT INTO portal_monitor_dispositivos (origem, origem_id, nome, ip, ips, loja, grupo, monitorar)
                   VALUES ('manual', NULL, ?, ?, ?, ?, ?, ?)")
        ->execute([$nome, trim($ip), trim($ip), monitor_loja_curta($loja), $grupo, (int) $g['monitorar_novos']]);
    return (int) $pdo->lastInsertId();
}

function monitor_manual_atualizar(PDO $pdo, int $id, string $nome, string $ip, string $loja, string $grupo): void
{
    if (trim($nome) === '') throw new \InvalidArgumentException('nome obrigatório');
    if (!monitor_ip_valido($ip)) throw new \InvalidArgumentException('IP inválido');
    if (monitor_grupo($pdo, $grupo) === null) throw new \InvalidArgumentException('grupo inexistente');
    $pdo->prepare("UPDATE portal_monitor_dispositivos SET nome = ?, ip = ?, ips = ?, loja = ?, grupo = ?
                   WHERE id = ? AND origem = 'manual'")
        ->execute([trim($nome), trim($ip), trim($ip), monitor_loja_curta($loja), $grupo, $id]);
}

/** Só manuais — os do inventário se desligam com a chave Monitorar. */
function monitor_manual_excluir(PDO $pdo, int $id): void
{
    $pdo->prepare("DELETE FROM portal_monitor_dispositivos WHERE id = ? AND origem = 'manual'")->execute([$id]);
}

/** Gera texto de resumo de latência para rotina diária. */
function monitor_resumo_latencia_texto(array $status): string
{
    $linhas = [];
    foreach ($status as $ip => $s) {
        $lat = $s['latencia_ms'] !== null ? $s['latencia_ms'] . 'ms' : 'down';
        $linhas[] = "$ip: $lat";
    }
    return "Latência: " . implode(' | ', $linhas);
}

/**
 * Liga "Monitorar" em tudo que o Dude monitora hoje (casando por IP com o
 * inventário) e cria como manual o que não está no inventário. Roda uma vez
 * só (flag monitor_semente_dude em wpp_cfg).
 * @return array ['ligados' => int, 'manuais' => int] ou [] se já rodou
 */
function monitor_semear_do_dude(PDO $pdo): array
{
    require_once __DIR__ . '/wpp/db.php';
    if (wpp_cfg_get('monitor_semente_dude', '') !== '') return [];

    $mapaGrupo = ['PDVs' => 'pdvs', 'Balanca' => 'balancas', 'Servidor' => 'maquinas-virtuais'];
    $ligados = 0;
    $manuais = 0;
    $dude = $pdo->query("SELECT nome, endereco, loja, categoria FROM portal_dude_estado
                         WHERE tipo = 'device' AND endereco <> ''")->fetchAll(PDO::FETCH_ASSOC);
    $upd = $pdo->prepare("UPDATE portal_monitor_dispositivos SET monitorar = 1
                          WHERE (ip_fixo = ? OR FIND_IN_SET(?, ips)) AND duplicado_de IS NULL AND removido_em IS NULL");
    foreach ($dude as $d) {
        $upd->execute([$d['endereco'], $d['endereco']]);
        if ($upd->rowCount() > 0) { $ligados += $upd->rowCount(); continue; }

        // já existe (qualquer origem) com esse IP, mesmo que já ligado? não duplica
        $st = $pdo->prepare("SELECT COUNT(*) FROM portal_monitor_dispositivos WHERE ip_fixo = ? OR FIND_IN_SET(?, ips)");
        $st->execute([$d['endereco'], $d['endereco']]);
        if ((int) $st->fetchColumn() > 0) continue;

        $id = monitor_manual_criar($pdo, (string) $d['nome'], (string) $d['endereco'], (string) $d['loja'],
                                   $mapaGrupo[$d['categoria']] ?? 'pcs-retaguarda');
        monitor_set_monitorar($pdo, $id, true);
        $manuais++;
    }
    wpp_cfg_set('monitor_semente_dude', date('Y-m-d H:i:s'));
    return ['ligados' => $ligados, 'manuais' => $manuais];
}

/* ───────────────────────────── Adaptadores para Central de Alertas ───────────────────────────── */

/** @return array ocorrências: cada uma ['chave','titulo','loja','categoria','detalhe', 'latencia'] */
function monitor_check_tipo(PDO $pdo, string $tipo): array
{
    // Mapeamento do tipo de alerta do monitor para o grupo de dispositivos
    $grupoMap = [
        'device' => null, // 'device' deve checar TODOS os grupos
        'link'   => 'firewalls',
        'latencia' => 'firewalls',
        'ligado_muito_tempo' => 'pdvs',
    ];

    $grupo = $grupoMap[$tipo] ?? null;

    $sql = "SELECT d.id, d.nome, d.ip AS endereco, d.loja, d.grupo AS categoria, 'confirmado via ping direto do portal' AS detalhe, d.status_desde
         FROM portal_monitor_dispositivos d
         JOIN portal_monitor_grupos g ON g.grupo = d.grupo
         WHERE d.status = 'down' AND d.monitorar = 1 AND (d.removido_em IS NULL OR d.removido_em = '')";

    // Regra específica para o alerta de equipamento ligado há muito tempo
    if ($tipo === 'ligado_muito_tempo') {
        $sql = "SELECT d.id, d.nome, d.ip AS endereco, d.loja, d.grupo AS categoria,
                       CONCAT('ligado continuamente há ', TIMESTAMPDIFF(HOUR, d.status_desde, NOW()), 'h (limite: ', g.max_horas, 'h)') AS detalhe,
                       d.status_desde
                FROM portal_monitor_dispositivos d
                JOIN portal_monitor_grupos g ON g.grupo = d.grupo
                WHERE d.status = 'up' AND d.monitorar = 1 AND (d.removido_em IS NULL OR d.removido_em = '')
                  AND g.max_horas > 0
                  AND d.status_desde <= NOW() - INTERVAL g.max_horas HOUR";
    }

    if ($grupo && $tipo !== 'ligado_muito_tempo') {
        $sql .= " AND d.grupo = ?";
        $st = $pdo->prepare($sql);
        $st->execute([$grupo]);
    } else {
        $st = $pdo->prepare($sql);
        $st->execute();
    }

    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // --- BUSCA LATÊNCIA AO VIVO ---
        $status_monitor = monitor_status_por_ips($pdo, [$r['endereco']]);
        $latencia = $status_monitor[$r['endereco']]['latencia_ms'] ?? null;

        $desde = date('H:i', strtotime($r['status_desde']));
        $out[] = [
            'chave'     => 'monitor:' . $tipo . ':' . $r['id'],
            'titulo'    => $r['nome'],
            'loja'      => (string) $r['loja'],
            'categoria' => (string) $r['categoria'],
            'detalhe'   => trim(trim($r['endereco'] . ' · ' . $r['detalhe'], ' ·')) . " (desde {$desde})",
            'desde'     => (string) $r['status_desde'],
            'latencia'  => $latencia,
        ];
    }

    // Tipos escopados ao grupo "pdvs" (device/ligado_muito_tempo) respeitam o
    // horário por categoria/loja e feriado — checam o mesmo PDV, então o silêncio
    // configurado tem que valer pros dois, não só pro "device". Fix 2026-10-10: ligado_muito_tempo
    // vazava notificação fora do horário porque só "device" era filtrado.
    // Link/Latência (infra, não depende de loja/horário) continuam sempre alertando —
    // decisão antiga do usuário (era assim no The Dude também).
    // Fix 2026-10-11: removido "sem_contato" (tipo próprio "Monitor de rede parado") — era
    // a MESMA query de equipamento fora do ar que "device" já cobre, só filtrada a grupo='pdvs',
    // gerando 🔔/✅ duplicado no WhatsApp pro mesmo PDV (ver backlog_monitor-sem-contato-duplica-device).
    // Fix 2026-10-12: removido "service" (tipo "Serviço offline") pelo mesmo motivo — "device"
    // já checa TODOS os grupos (grupo=null), incluindo "servidores-mgv", então os 2 servidores
    // MGV monitorados geravam 🔔/✅ duplicado (um por "device", outro por "service").
    // Fix 2026-10-13: fora da janela/feriado, a linha era REMOVIDA do array (array_filter)
    // em vez de só marcada — isso fazia gat_alertas_tipo() achar que o PDV "voltou" (chave
    // desapareceu de $atuais) e disparar ✅ + apagar a ocorrência mesmo com o PDV ainda caído.
    // Agora mantém a linha e só acrescenta 'silenciado', pra quem consome decidir o que fazer
    // (ver backlog_monitor-sem-contato-duplica-device / spec 2026-10-13-fix-alerta-falso-positivo-horario-silencio).
    if (in_array($tipo, ['device', 'ligado_muito_tempo'], true)) {
        foreach ($out as &$o) {
            $o['silenciado'] = !monitor_categoria_no_horario($pdo, $o['categoria'], $o['loja']) || monitor_feriado_hoje($pdo, $o['loja']);
        }
        unset($o);
    }

    return $out;
}

function alerta_check_monitor_device(PDO $pdo, array $p): array { return monitor_check_tipo($pdo, 'device'); }
function alerta_check_monitor_link(PDO $pdo, array $p): array { return monitor_check_tipo($pdo, 'link'); }
function alerta_check_monitor_latencia(PDO $pdo, array $p): array { return monitor_check_tipo($pdo, 'latencia'); }
function alerta_check_monitor_ligado_muito_tempo(PDO $pdo, array $p): array { return monitor_check_tipo($pdo, 'ligado_muito_tempo'); }

/* ───────────────────── Silêncio por horário / feriado (equipamento fora do ar) ─────────────────────
 * Portado do antigo dude_lib.php (The Dude, removido do git em 637804c/c1051c3) — a lógica e as
 * tabelas (portal_dude_categoria_config/portal_dude_horario_excecao/portal_dude_feriado) continuam
 * as mesmas, só o nome das funções mudou pra refletir a nova casa. 2026-10-04: o scp de deploy nunca
 * chegou a apagar dude_config.php/dude_lib.php de produção, então essa configuração ficava sendo
 * salva só que sem efeito nenhum — monitor_check_tipo() nunca lia essas tabelas até este fix.
 */

/**
 * true = agora está dentro do horário em que o alerta de "fora do ar" dessa categoria/loja deve
 * disparar normalmente.
 *
 * $loja opcional: se houver uma exceção cadastrada pra (categoria, loja, dia da semana de hoje) em
 * portal_dude_horario_excecao, ela manda — senão cai no horário padrão da categoria.
 */
function monitor_categoria_no_horario(PDO $pdo, string $categoria, string $loja = ''): bool
{
    if ($categoria === '') return true;
    $categoria = strtolower(trim($categoria));

    $ini = null;
    $fim = null;

    if ($loja !== '') {
        $st = $pdo->prepare(
            "SELECT horario_inicio, horario_fim FROM portal_dude_horario_excecao
             WHERE LOWER(categoria) = LOWER(?) AND loja = ? AND dia_semana = ?"
        );
        $st->execute([$categoria, $loja, (int) date('w')]);
        $exc = $st->fetch(PDO::FETCH_ASSOC);
        if ($exc) {
            $ini = (string) $exc['horario_inicio'];
            $fim = (string) $exc['horario_fim'];
        }
    }

    if ($ini === null) {
        $st = $pdo->prepare("SELECT horario_inicio, horario_fim FROM portal_dude_categoria_config WHERE LOWER(categoria) = LOWER(?)");
        $st->execute([$categoria]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['horario_inicio'] === null || $row['horario_fim'] === null) return true;
        $ini = (string) $row['horario_inicio'];
        $fim = (string) $row['horario_fim'];
    }

    $agora = date('H:i:s');
    if ($ini <= $fim) return $agora >= $ini && $agora <= $fim;
    return $agora >= $ini || $agora <= $fim; // janela cruza meia-noite
}

/** true = hoje está marcado como feriado (sem notificação) pra essa loja — via linha específica ou '' (todas as lojas). */
function monitor_feriado_hoje(PDO $pdo, string $loja): bool
{
    $st = $pdo->prepare(
        "SELECT 1 FROM portal_dude_feriado WHERE data = CURDATE() AND (loja = '' OR loja = ?) LIMIT 1"
    );
    $st->execute([$loja]);
    return (bool) $st->fetchColumn();
}

/**
 * Horário padrão por grupo — 1 linha por grupo cadastrado em portal_monitor_grupos (não só os que
 * já têm config salva), pra tela de edição mostrar todos.
 */
function monitor_categoria_config_listar(PDO $pdo): array
{
    return $pdo->query(
        "SELECT v.grupo AS categoria, c.horario_inicio, c.horario_fim, c.ligado_horas_max
         FROM portal_monitor_grupos v
         LEFT JOIN portal_dude_categoria_config c ON c.categoria = v.grupo
         ORDER BY v.nome"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** Upsert do horário padrão + limiar de "ligado há muito tempo" de uma categoria (grupo). */
function monitor_categoria_config_salvar(PDO $pdo, string $categoria, ?string $horarioInicio, ?string $horarioFim, ?int $ligadoHorasMax): void
{
    $categoria = strtolower(trim($categoria));
    $pdo->prepare(
        "INSERT INTO portal_dude_categoria_config (categoria, horario_inicio, horario_fim, ligado_horas_max)
         VALUES (?,?,?,?)
         ON DUPLICATE KEY UPDATE horario_inicio=VALUES(horario_inicio), horario_fim=VALUES(horario_fim),
             ligado_horas_max=VALUES(ligado_horas_max)"
    )->execute([$categoria, $horarioInicio, $horarioFim, $ligadoHorasMax]);
}

/** Todas as exceções por loja/dia da semana, ordenadas pra exibição na tela. */
function monitor_horario_excecao_listar(PDO $pdo): array
{
    return $pdo->query(
        "SELECT categoria, loja, dia_semana, horario_inicio, horario_fim
         FROM portal_dude_horario_excecao
         ORDER BY categoria, loja, dia_semana"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Upsert de 1 exceção (categoria, loja, dia_semana). Passar horarioInicio OU horarioFim como null
 * remove a exceção (volta a usar o horário padrão da categoria pra essa loja/dia).
 */
function monitor_horario_excecao_salvar(PDO $pdo, string $categoria, string $loja, int $diaSemana, ?string $horarioInicio, ?string $horarioFim): void
{
    $categoria = strtolower(trim($categoria));
    if ($horarioInicio === null || $horarioFim === null) {
        monitor_horario_excecao_excluir($pdo, $categoria, $loja, $diaSemana);
        return;
    }
    $pdo->prepare(
        "INSERT INTO portal_dude_horario_excecao (categoria, loja, dia_semana, horario_inicio, horario_fim)
         VALUES (?,?,?,?,?)
         ON DUPLICATE KEY UPDATE horario_inicio=VALUES(horario_inicio), horario_fim=VALUES(horario_fim)"
    )->execute([$categoria, $loja, $diaSemana, $horarioInicio, $horarioFim]);
}

/** Remove a exceção de (categoria, loja, dia_semana) — volta ao horário padrão da categoria. */
function monitor_horario_excecao_excluir(PDO $pdo, string $categoria, string $loja, int $diaSemana): void
{
    $categoria = strtolower(trim($categoria));
    $pdo->prepare(
        "DELETE FROM portal_dude_horario_excecao WHERE LOWER(categoria) = LOWER(?) AND loja = ? AND dia_semana = ?"
    )->execute([$categoria, $loja, $diaSemana]);
}

/** Lista de feriados cadastrados (passados e futuros — a tela decide o que mostrar). */
function monitor_feriado_listar(PDO $pdo): array
{
    return $pdo->query(
        "SELECT data, loja FROM portal_dude_feriado ORDER BY data DESC, loja"
    )->fetchAll(PDO::FETCH_ASSOC);
}

/** Cadastra 1 feriado. $loja = '' silencia TODAS as lojas nessa data. */
function monitor_feriado_salvar(PDO $pdo, string $data, string $loja): void
{
    $pdo->prepare(
        "INSERT IGNORE INTO portal_dude_feriado (data, loja) VALUES (?, ?)"
    )->execute([$data, $loja]);
}

/** Remove 1 feriado cadastrado. */
function monitor_feriado_excluir(PDO $pdo, string $data, string $loja): void
{
    $pdo->prepare("DELETE FROM portal_dude_feriado WHERE data = ? AND loja = ?")->execute([$data, $loja]);
}

/**
 * innerHTML do corpo da seção — reusada pelos 5 tipos do monitor.
 */
function alerta_render_monitor(array $ocorr, string $tipo = ''): string
{
    if (!$ocorr) {
        return '<div class="vazio"><i class="bi bi-check-circle-fill me-1"></i>Nada fora do ar.</div>';
    }
    $H = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

    // --- LÓGICA DE COR DA LATÊNCIA ---
    $corLatencia = function($ms) {
        if ($ms === null) return '#9ca3af'; // cinza (sem latência)
        if ($ms < 10) return '#10b981'; // verde
        if ($ms <= 30) return '#f59e0b'; // amarelo
        return '#ef4444'; // vermelho
    };

    $temAgrupamento = (bool) array_filter(
        $ocorr,
        fn($o) => trim((string) ($o['categoria'] ?? '')) !== '' || trim((string) ($o['loja'] ?? '')) !== ''
    );

    if (!$temAgrupamento) {
        $out = '<table><thead><tr><th>Dispositivo/Enlace</th><th>Detalhe</th><th>Latência</th><th></th></tr></thead><tbody>';
        foreach ($ocorr as $o) {
            $lat = $o['latencia'] !== null ? $o['latencia'] . ' ms' : 'N/A';
            $cor = $corLatencia($o['latencia']);
            $out .= '<tr><td style="font-weight:600">' . $H($o['titulo']) . '</td>'
                  . '<td style="color:#6b7280">' . $H($o['detalhe']) . '</td>'
                  . '<td style="color:' . $cor . '; font-weight:600">' . $lat . '</td>'
                  . '<td>' . alerta_botao_dispensar_html($tipo, (string) $o['chave']) . '</td></tr>';
        }
        return $out . '</tbody></table>';
    }

    $porCategoria = [];
    foreach ($ocorr as $o) {
        $cat  = trim((string) ($o['categoria'] ?? '')) ?: 'Sem categoria';
        $loja = trim((string) ($o['loja'] ?? '')) ?: 'Sem loja';
        $porCategoria[$cat][$loja][] = $o;
    }
    ksort($porCategoria, SORT_NATURAL | SORT_FLAG_CASE);

    $out = '';
    foreach ($porCategoria as $cat => $porLoja) {
        ksort($porLoja, SORT_NATURAL | SORT_FLAG_CASE);
        $totalCat = array_sum(array_map('count', $porLoja));
        $out .= '<div class="loja-h" style="font-size:.9rem"><i class="bi bi-tag-fill"></i> ' . $H($cat)
              . ' <span style="color:#9ca3af;font-weight:400">(' . $totalCat . ')</span></div>';
        foreach ($porLoja as $loja => $itens) {
            $out .= '<div class="loja-h" style="margin-left:1rem;font-size:.82rem"><i class="bi bi-shop"></i> ' . $H($loja)
                  . ' <span style="color:#9ca3af;font-weight:400">(' . count($itens) . ')</span></div><table><tbody>';
            foreach ($itens as $o) {
                $lat = $o['latencia'] !== null ? $o['latencia'] . ' ms' : 'N/A';
                $cor = $corLatencia($o['latencia']);
                $out .= '<tr><td style="font-weight:600">' . $H($o['titulo']) . '</td>'
                      . '<td style="color:#6b7280">' . $H($o['detalhe']) . '</td>'
                      . '<td style="color:' . $cor . '; font-weight:600">' . $lat . '</td>'
                      . '<td>' . alerta_botao_dispensar_html($tipo, (string) $o['chave']) . '</td></tr>';
            }
            $out .= '</tbody></table>';
        }
    }
    return $out;
}


/** "time=0.482 ms" -> 0.48. Sem resposta -> null. */
function monitor_parse_latencia(string $saida): ?float
{
    return preg_match('/time[=<]([\d.]+)\s*ms/', $saida, $m) ? round((float) $m[1], 2) : null;
}

/**
 * Pinga vários IPs AO MESMO TEMPO (1 processo `ping` por IP, via proc_open) —
 * a rodada inteira leva ~1 s, não importa quantos estão fora. O worker não tem
 * fping; o ping do iputils já está na imagem.
 * Seam de teste: $GLOBALS['__monitor_ping_fake'] = fn(string $ip): ?float.
 *
 * @return array ip => latência em ms (float) ou null se não respondeu
 */
function monitor_ping_lote(array $ips, array $pacotes = []): array
{
    // $pacotes: ip => quantos pacotes (1..5) — basta 1 resposta pra contar como no ar
    $ips = array_values(array_unique(array_filter($ips, 'monitor_ip_valido')));
    if (!$ips) return [];

    if (isset($GLOBALS['__monitor_ping_fake']) && is_callable($GLOBALS['__monitor_ping_fake'])) {
        $out = [];
        foreach ($ips as $ip) $out[$ip] = ($GLOBALS['__monitor_ping_fake'])($ip);
        return $out;
    }

    $procs = [];
    foreach ($ips as $ip) {
        $c = max(1, min(5, (int) ($pacotes[$ip] ?? 1)));
        $cmd = $c > 1 ? "ping -n -c $c -i 0.2 -W 1 " : 'ping -n -c 1 -W 1 ';
        $p = proc_open($cmd . escapeshellarg($ip), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($p)) continue;
        stream_set_blocking($pipes[1], false);
        $procs[$ip] = ['p' => $p, 'out' => $pipes[1], 'err' => $pipes[2], 'buf' => ''];
    }

    $prazo = microtime(true) + 3.0; // -W 1 termina em ~1 s; 3 s é margem pra máquina carregada
    $res = array_fill_keys($ips, null);
    while ($procs && microtime(true) < $prazo) {
        foreach ($procs as $ip => &$pr) {
            $pr['buf'] .= (string) stream_get_contents($pr['out']);
            if (!proc_get_status($pr['p'])['running']) {
                $pr['buf'] .= (string) stream_get_contents($pr['out']);
                $res[$ip] = monitor_parse_latencia($pr['buf']);
                fclose($pr['out']);
                fclose($pr['err']);
                proc_close($pr['p']);
                unset($procs[$ip]);
            }
        }
        unset($pr);
        if ($procs) usleep(20000);
    }
    foreach ($procs as $pr) { // passou do prazo: conta como sem resposta
        proc_terminate($pr['p']);
        fclose($pr['out']);
        fclose($pr['err']);
        proc_close($pr['p']);
    }
    return $res;
}

/** Equipamento que bloqueia ICMP: testa a porta TCP cadastrada. Latência = tempo do connect. */
function monitor_tcp(string $ip, int $porta): ?float
{
    if (isset($GLOBALS['__monitor_ping_fake']) && is_callable($GLOBALS['__monitor_ping_fake'])) {
        return ($GLOBALS['__monitor_ping_fake'])($ip);
    }
    $t = microtime(true);
    $c = @fsockopen($ip, $porta, $errno, $errstr, 1.0);
    if ($c === false) return null;
    fclose($c);
    return round((microtime(true) - $t) * 1000, 2);
}

/** Portas testadas quando o ping falha — PC/PDV com firewall bloqueando ICMP ainda abre VNC e compartilhamento. */
const MONITOR_PORTAS_RESERVA = [5900, 445];

/**
 * Testa várias (ip, porta) TCP AO MESMO TEMPO (connect assíncrono + select) —
 * só roda pra quem já falhou no ping, então custa ~1 s no pior caso.
 * Seam de teste: $GLOBALS['__monitor_tcp_fake'] = fn(string $ip, int $porta): ?float.
 * Com o seam de ping ligado e sem o de TCP, nunca bate na rede (testes).
 *
 * @param array $alvos lista de [ip, porta]
 * @return array "ip:porta" => latência em ms ou null
 */
function monitor_tcp_lote(array $alvos, float $timeout = 1.0): array
{
    $res = [];
    foreach ($alvos as [$ip, $porta]) $res["$ip:$porta"] = null;
    if (!$res) return [];

    if (isset($GLOBALS['__monitor_tcp_fake']) && is_callable($GLOBALS['__monitor_tcp_fake'])) {
        foreach ($alvos as [$ip, $porta]) $res["$ip:$porta"] = ($GLOBALS['__monitor_tcp_fake'])((string) $ip, (int) $porta);
        return $res;
    }
    if (isset($GLOBALS['__monitor_ping_fake'])) return $res;

    $socks = [];
    $t0 = microtime(true);
    foreach ($alvos as [$ip, $porta]) {
        if (!monitor_ip_valido((string) $ip)) continue;
        $s = @stream_socket_client("tcp://$ip:$porta", $errno, $errstr, $timeout,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if ($s !== false) { stream_set_blocking($s, false); $socks["$ip:$porta"] = $s; }
    }
    $prazo = $t0 + $timeout;
    while ($socks && microtime(true) < $prazo) {
        $w = array_values($socks);
        $r = $x = null;
        if (@stream_select($r, $w, $x, 0, 50000) === false) break;
        foreach ($w as $s) {
            $k = array_search($s, $socks, true);
            // "gravável" = conectou OU recusou; só o conectado tem ponta remota
            if (@stream_socket_get_name($s, true) !== false) $res[$k] = round((microtime(true) - $t0) * 1000, 2);
            fclose($s);
            unset($socks[$k]);
        }
    }
    foreach ($socks as $s) fclose($s);
    return $res;
}

/**
 * Regra de estado — PURA. Recebe o estado atual do equipamento e o resultado
 * do ping desta rodada; devolve o novo estado.
 *   - up: cai só na N-ésima falha seguida ("caiu"); caído desde a 1ª falha.
 *     Voltar antes disso = queda curta (reinício), registrada, sem transição.
 *   - down: volta só no M-ésimo sucesso seguido ("voltou").
 *   - desconhecido (recém-ligado): 1 sucesso = up; N falhas = down, sem
 *     transição (não dá pra dizer que "caiu" se nunca foi visto no ar).
 *
 * @param array $d status, status_desde, falhas_seguidas, sucessos_seguidos, falha_desde
 * @return array mesmos campos + transicao ('caiu'|'voltou'|null) + queda_curta (array|null)
 */
function monitor_aplicar_resultado(array $d, bool $ok, int $falhasParaCair, int $sucessosParaVoltar, string $agora): array
{
    $n = [
        'status'            => (string) $d['status'],
        'status_desde'      => $d['status_desde'] ?? null,
        'falhas_seguidas'   => (int) ($d['falhas_seguidas'] ?? 0),
        'sucessos_seguidos' => (int) ($d['sucessos_seguidos'] ?? 0),
        'falha_desde'       => $d['falha_desde'] ?? null,
        'transicao'         => null,
        'queda_curta'       => null,
    ];

    if ($ok) {
        if ($n['status'] === 'down') {
            $n['sucessos_seguidos']++;
            if ($n['sucessos_seguidos'] >= $sucessosParaVoltar) {
                $n = array_merge($n, ['status' => 'up', 'status_desde' => $agora, 'transicao' => 'voltou',
                                      'falhas_seguidas' => 0, 'sucessos_seguidos' => 0, 'falha_desde' => null]);
            }
        } elseif ($n['status'] === 'desconhecido') {
            $n = array_merge($n, ['status' => 'up', 'status_desde' => $agora,
                                  'falhas_seguidas' => 0, 'sucessos_seguidos' => 0, 'falha_desde' => null]);
        } else { // up
            if ($n['falhas_seguidas'] > 0) {
                $n['queda_curta'] = ['inicio' => $n['falha_desde'] ?? $agora, 'fim' => $agora, 'falhas' => $n['falhas_seguidas']];

                // SE A QUEDA FOR LONGA (> 15min), FORÇA O RESET DO CONTADOR
                $inicioQueda = strtotime($n['queda_curta']['inicio']);
                $fimQueda    = strtotime($agora);
                if (($fimQueda - $inicioQueda) > 900) {
                    $n['status_desde'] = $agora;
                }
            }
            $n['falhas_seguidas'] = 0;
            $n['falha_desde'] = null;
        }
        return $n;
    }

    // falhou
    $n['sucessos_seguidos'] = 0;
    $n['falhas_seguidas']++;
    $n['falha_desde'] ??= $agora;
    if ($n['status'] !== 'down' && $n['falhas_seguidas'] >= $falhasParaCair) {
        $n['transicao']    = $n['status'] === 'up' ? 'caiu' : null;
        $n['status']       = 'down';
        $n['status_desde'] = $n['falha_desde'];
    }
    return $n;
}

/**
 * Uma rodada: pinga (em paralelo) os equipamentos com Monitorar ligado cujo
 * intervalo do grupo venceu, aplica a regra de estado e grava. MODO SOMBRA:
 * só escreve nas tabelas do monitor.
 *
 * @param int[]|null $somenteIds restringe a esses ids (testes) — aí também não grava o heartbeat
 * @return array ['pingados'=>int, 'ms'=>int, 'caiu'=>string[], 'voltou'=>string[], 'quedas_curtas'=>int]
 */
function monitor_rodada(PDO $pdo, ?array $somenteIds = null): array
{
    $t0 = microtime(true);
    $vazio = ['pingados' => 0, 'ms' => 0, 'caiu' => [], 'voltou' => [], 'quedas_curtas' => 0];
    $agora = (string) $pdo->query("SELECT NOW()")->fetchColumn();

    $sql = "SELECT d.*, g.falhas_para_cair, g.sucessos_para_voltar, g.pacotes
            FROM portal_monitor_dispositivos d
            JOIN portal_monitor_grupos g ON g.grupo = d.grupo
            WHERE d.monitorar = 1 AND d.removido_em IS NULL AND d.duplicado_de IS NULL
              AND (d.ip_fixo IS NOT NULL OR d.ips IS NOT NULL)
              AND (d.ultimo_ping IS NULL OR d.ultimo_ping <= NOW() - INTERVAL (g.intervalo_seg - 5) SECOND)";
    $args = [];
    if ($somenteIds !== null) {
        if (!$somenteIds) return $vazio;
        $sql .= ' AND d.id IN (' . implode(',', array_fill(0, count($somenteIds), '?')) . ')';
        $args = array_map('intval', $somenteIds);
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    $disps = $st->fetchAll(PDO::FETCH_ASSOC);

    // IPs de cada equipamento: o fixo, ou todos os candidatos do inventário
    $ipsDe = [];
    $paraPing = [];
    $pacotesDe = [];
    foreach ($disps as $d) {
        $lista = $d['ip_fixo'] ? [$d['ip_fixo']] : array_values(array_filter(explode(',', (string) $d['ips'])));
        $ipsDe[$d['id']] = $lista;
        if (!$d['porta_tcp']) {
            array_push($paraPing, ...$lista);
            foreach ($lista as $ip) $pacotesDe[$ip] = max($pacotesDe[$ip] ?? 1, (int) $d['pacotes']);
        }
    }
    $lote = monitor_ping_lote($paraPing, $pacotesDe);

    $upd = $pdo->prepare("UPDATE portal_monitor_dispositivos SET status = ?, status_desde = ?, falhas_seguidas = ?,
            sucessos_seguidos = ?, falha_desde = ?, ultimo_ping = ?, latencia_ms = ?,
            ip_respondeu = COALESCE(?, ip_respondeu) WHERE id = ?");
    $insQueda = $pdo->prepare("INSERT INTO portal_monitor_quedas_curtas (dispositivo_id, inicio, fim, falhas) VALUES (?,?,?,?)");
    $res = array_merge($vazio, ['pingados' => count($disps)]);

    // 1º IP (na ordem de preferência) que respondeu
    $achado = [];
    foreach ($disps as $d) {
        $achado[$d['id']] = [null, null];
        foreach ($ipsDe[$d['id']] as $ip) {
            $l = $d['porta_tcp'] ? monitor_tcp($ip, (int) $d['porta_tcp']) : ($lote[$ip] ?? null);
            if ($l !== null) { $achado[$d['id']] = [$l, $ip]; break; }
        }
    }

    // ping falhou (e não tem porta própria): tenta VNC/compartilhamento antes de contar falha
    $alvos = [];
    foreach ($disps as $d) {
        if ($achado[$d['id']][1] !== null || $d['porta_tcp']) continue;
        foreach ($ipsDe[$d['id']] as $ip) foreach (MONITOR_PORTAS_RESERVA as $p) $alvos[] = [$ip, $p];
    }
    $tcp = monitor_tcp_lote($alvos);
    foreach ($disps as $d) {
        if ($achado[$d['id']][1] !== null || $d['porta_tcp']) continue;
        foreach ($ipsDe[$d['id']] as $ip) foreach (MONITOR_PORTAS_RESERVA as $p) {
            if (($tcp["$ip:$p"] ?? null) !== null && $achado[$d['id']][1] === null) $achado[$d['id']] = [$tcp["$ip:$p"], $ip];
        }
    }

    foreach ($disps as $d) {
        [$lat, $ipOk] = $achado[$d['id']];
        $n = monitor_aplicar_resultado($d, $ipOk !== null, (int) $d['falhas_para_cair'], (int) $d['sucessos_para_voltar'], $agora);
        $upd->execute([$n['status'], $n['status_desde'], $n['falhas_seguidas'], $n['sucessos_seguidos'],
                       $n['falha_desde'], $agora, $lat, $ipOk, $d['id']]);
        if ($n['queda_curta']) {
            $insQueda->execute([$d['id'], $n['queda_curta']['inicio'], $n['queda_curta']['fim'], $n['queda_curta']['falhas']]);
            $res['quedas_curtas']++;
        }
        if ($n['transicao']) $res[$n['transicao']][] = (string) $d['nome'];
    }

    $res['ms'] = (int) round((microtime(true) - $t0) * 1000);
    if ($somenteIds === null) {
        wpp_cfg_set('monitor_ultima_rodada', $agora); // heartbeat — o "sem contato" da etapa 3 olha isto
        wpp_cfg_set('monitor_rodada_ms', (string) $res['ms']);
        wpp_cfg_set('monitor_rodada_qtd', (string) $res['pingados']);
    }
    return $res;
}

/* ───────────────────────────── Virada (etapa 3) ───────────────────────────── */

/**
 * Regra do espelho — PURA. Compara o estado do monitor com portal_dude_estado
 * (o que a Central de Alertas lê) e diz o que mudar. Reconciliação, não só
 * transição: se uma gravação se perder, a próxima rodada corrige sozinha
 * (o problema que o Dude tinha — aviso perdido = estado errado pra sempre).
 *   - status diferente -> gravar, com atualizado_em = "desde" do monitor
 *   - mesmo status -> nunca mexe no atualizado_em ("nesse estado desde" é o
 *     que o "ligado muito tempo" usa); só corrige nome/endereço/loja/categoria
 *   - linha de device que não é de equipamento monitorado -> remover
 *   - desconhecido (ainda não pingado) -> não grava nem remove
 *
 * @param array $monitorados nome, status, status_desde, ip_respondeu, ips, ip_fixo, loja, categoria, falhas_para_cair
 * @param array $estado      linhas tipo='device' de portal_dude_estado
 * @return array ['gravar'=>linhas, 'metadados'=>linhas, 'remover'=>chaves]
 */
function monitor_espelho_diff(array $monitorados, array $estado): array
{
    $atual = [];
    foreach ($estado as $e) $atual[(string) $e['chave']] = $e;

    $out = ['gravar' => [], 'metadados' => [], 'remover' => []];
    $manter = [];
    foreach ($monitorados as $m) {
        $chave = (string) $m['nome'];
        $manter[$chave] = true;
        if (!in_array($m['status'], ['up', 'down'], true)) continue;

        $candidatos = array_values(array_filter(explode(',', (string) $m['ips'])));
        $linha = [
            'chave'     => $chave,
            'nome'      => $chave,
            'endereco'  => (string) ($m['ip_respondeu'] ?: ($m['ip_fixo'] ?: ($candidatos[0] ?? ''))),
            'loja'      => (string) $m['loja'],
            'categoria' => (string) $m['categoria'],
            'status'    => (string) $m['status'],
            'detalhe'   => $m['status'] === 'down'
                ? 'sem resposta a ping (' . (int) $m['falhas_para_cair'] . ' tentativas)'
                : 'respondendo a ping',
            'atualizado_em' => (string) ($m['status_desde'] ?: date('Y-m-d H:i:s')),
        ];

        $e = $atual[$chave] ?? null;
        if ($e === null || $e['status'] !== $linha['status']) {
            $out['gravar'][] = $linha;
        } elseif ($linha['atualizado_em'] && $e['atualizado_em'] < $linha['atualizado_em']) {
            // atualizado_em fossilizado (ex.: timestamp do Dude anterior à virada pro monitor):
            // atualiza só o timestamp, sem alterar o histórico de "desde quando está nesse estado".
            $out['gravar'][] = $linha;
        } elseif ($e['nome'] !== $linha['nome'] || $e['endereco'] !== $linha['endereco']
               || $e['loja'] !== $linha['loja'] || $e['categoria'] !== $linha['categoria']) {
            $out['metadados'][] = $linha;
        }
    }
    foreach ($atual as $chave => $_) {
        if (!isset($manter[(string) $chave])) $out['remover'][] = (string) $chave;
    }
    return $out;
}

/**
 * Aplica o espelho no banco. Chamado a cada rodada do worker, logo depois do
 * ping — a Central de Alertas (gat_alertas) roda na mesma passada, então o
 * ✅ "voltou" sai na hora. Categoria = nome do grupo (casa com
 * portal_dude_categoria_config: horário, ligado muito tempo).
 *
 * @return array ['gravados'=>chaves, 'metadados'=>int, 'removidos'=>chaves]
 */
function monitor_espelhar_estado(PDO $pdo): array
{
    $monitorados = $pdo->query(
        "SELECT d.nome, d.status, d.status_desde, d.ip_respondeu, d.ips, d.ip_fixo, d.loja,
                g.nome AS categoria, g.falhas_para_cair
         FROM portal_monitor_dispositivos d
         JOIN portal_monitor_grupos g ON g.grupo = d.grupo
         WHERE d.monitorar = 1 AND d.removido_em IS NULL AND d.duplicado_de IS NULL"
    )->fetchAll(PDO::FETCH_ASSOC);
    $estado = $pdo->query(
        "SELECT chave, nome, endereco, loja, categoria, status, atualizado_em
         FROM portal_dude_estado WHERE tipo = 'device'"
    )->fetchAll(PDO::FETCH_ASSOC);

    $diff = monitor_espelho_diff($monitorados, $estado);

    $grava = $pdo->prepare(
        "INSERT INTO portal_dude_estado (tipo, chave, nome, endereco, loja, categoria, status, detalhe, atualizado_em)
         VALUES ('device',?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE nome=VALUES(nome), endereco=VALUES(endereco), loja=VALUES(loja),
             categoria=VALUES(categoria), status=VALUES(status), detalhe=VALUES(detalhe), atualizado_em=VALUES(atualizado_em)"
    );
    foreach ($diff['gravar'] as $l) {
        $grava->execute([$l['chave'], $l['nome'], $l['endereco'], $l['loja'], $l['categoria'], $l['status'], $l['detalhe'], $l['atualizado_em']]);
    }
    $meta = $pdo->prepare(
        "UPDATE portal_dude_estado SET nome = ?, endereco = ?, loja = ?, categoria = ? WHERE tipo = 'device' AND chave = ?"
    );
    foreach ($diff['metadados'] as $l) {
        $meta->execute([$l['nome'], $l['endereco'], $l['loja'], $l['categoria'], $l['chave']]);
    }
    $del = $pdo->prepare("DELETE FROM portal_dude_estado WHERE tipo = 'device' AND chave = ?");
    foreach ($diff['remover'] as $c) $del->execute([$c]);

    return ['gravados' => array_column($diff['gravar'], 'chave'), 'metadados' => count($diff['metadados']), 'removidos' => $diff['remover']];
}

/* ───────────────────────────── VPN entre lojas (etapa 3b) ───────────────────────────── */

/** Margem pra considerar que um equipamento "caiu junto" com a VPN (o ping de PDV é mais lento que o da VPN). */
const MONITOR_VPN_MARGEM_SEG = 120;

/**
 * Ocorrências de VPN fora — PURA. 1 por loja, tipo dude_link reaproveitado
 * ("Enlace offline (VPN/Internet)" — o Dude nunca chegou a usar).
 *
 * @param array $fora loja => ['nome','ip','desde']
 * @param array $qtdPorLoja loja => quantos equipamentos monitorados da loja estão fora
 */
function monitor_vpn_ocorrencias(array $fora, array $qtdPorLoja): array
{
    $out = [];
    foreach ($fora as $loja => $f) {
        $n = (int) ($qtdPorLoja[$loja] ?? 0);
        $det = $f['ip'] . ' · sem resposta desde ' . date('H:i', strtotime($f['desde']));
        if ($n > 0) $det .= " · {$n} equipamentos sem comunicação";
        $out[] = [
            'chave'     => 'dude:link:' . $loja,
            'titulo'    => 'VPN ' . $loja,
            'loja'      => (string) $loja,
            'categoria' => 'VPN entre lojas',
            'detalhe'   => $det,
        ];
    }
    return $out;
}

/**
 * Tira da lista de devices fora os que caíram junto com a VPN da loja deles
 * (a VPN já avisa, com a contagem) — PURA. Quem já estava fora antes da VPN
 * cair (além da margem) continua: se sumisse, o motor mandaria um ✅ falso.
 *
 * @param array $ocorr ocorrências de device com 'loja' e 'desde' (DATETIME)
 * @param array $fora  loja => ['desde', ...]
 */
function monitor_vpn_suprimir(array $ocorr, array $fora): array
{
    if (!$fora) return $ocorr;
    return array_values(array_filter($ocorr, function ($o) use ($fora) {
        $f = $fora[$o['loja'] ?? ''] ?? null;
        if ($f === null || empty($o['desde'])) return true;
        return strtotime($o['desde']) < strtotime($f['desde']) - MONITOR_VPN_MARGEM_SEG;
    }));
}

/**
 * Lojas com a VPN fora = pfSense de OUTRA loja (não a rede do servidor do
 * portal) monitorado e caído. @return loja => ['nome','ip','desde']
 */
function monitor_vpn_fora(PDO $pdo): array
{
    $st = $pdo->prepare(
        "SELECT nome, loja, COALESCE(ip_fixo, ip) AS ip, status_desde
         FROM portal_monitor_dispositivos
         WHERE grupo = 'firewalls' AND monitorar = 1 AND removido_em IS NULL AND status = 'down'
           AND COALESCE(ip_fixo, ip) NOT LIKE ?"
    );
    $st->execute([MONITOR_REDE_SERVIDOR . '%']);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(string) $r['loja']] = ['nome' => $r['nome'], 'ip' => (string) $r['ip'], 'desde' => (string) $r['status_desde']];
    }
    return $out;
}

/** Quantos equipamentos monitorados (fora o pfSense) estão fora, por loja. */
function monitor_qtd_fora_por_loja(PDO $pdo): array
{
    return $pdo->query(
        "SELECT loja, COUNT(*) FROM portal_monitor_dispositivos
         WHERE monitorar = 1 AND removido_em IS NULL AND status = 'down' AND grupo <> 'firewalls'
         GROUP BY loja"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * Chamado pelo worker a cada passada (~30 s), ANTES da checagem do WhatsApp —
 * WhatsApp fora do ar não pode parar o monitoramento. Sincroniza com o
 * inventário a cada 10 min e roda a rodada de ping.
 */
function monitor_gatilho(PDO $pdo): void
{
    $ultSinc = (string) wpp_cfg_get('monitor_ultima_sinc', '');
    if ($ultSinc === '' || time() - strtotime($ultSinc) >= 600) {
        monitor_sincronizar($pdo);
        wpp_cfg_set('monitor_ultima_sinc', date('Y-m-d H:i:s'));
    }
    monitor_rodada($pdo);
    monitor_espelhar_estado($pdo); // etapa 3: o monitor manda na Central de Alertas
}
