<?php

namespace GlpiPlugin\Tonerqr;

use CommonDBTM;
use Session;

/**
 * Requisição de toner. Fase 1: estados e metadados; as regras RN01 a RN09 entram na Fase 3.
 */
class Request extends CommonDBTM
{
    public static $rightname = 'plugin_tonerqr_request';

    public $dohistory = false;

    public const STATUS_PENDING   = 'pending';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED   = 'expired';

    // Estados da tela de entrega (resultado de inspectQr)
    public const STATE_READY              = 'ready';
    public const STATE_INVALID            = 'invalid';            // assinatura/token inválido, adulterado ou substituído
    public const STATE_QR_EXPIRED         = 'qr_expired';
    public const STATE_ALREADY_DELIVERED  = 'already_delivered';
    public const STATE_CANCELLED          = 'cancelled';
    public const STATE_RESERVATION_EXPIRED = 'reservation_expired';
    public const STATE_NO_PERMISSION      = 'no_permission';
    public const STATE_SAME_USER          = 'same_user';
    public const STATE_NO_STOCK           = 'no_stock';
    public const STATE_BLOCKED            = 'blocked';            // muitas leituras inválidas seguidas
    public const STATE_ERROR              = 'error';
    public const STATE_EMPTY_REQUIRED     = 'empty_required';

    /** Bloqueio por tentativas inválidas: LOCK_THRESHOLD leituras inválidas em LOCK_WINDOW s bloqueiam por LOCK_DURATION s. */
    public const LOCK_THRESHOLD = 5;
    public const LOCK_WINDOW    = 600;
    public const LOCK_DURATION  = 300;

    public static function getTypeName($nb = 0)
    {
        return _n('Requisição de toner', 'Requisições de toner', $nb, 'tonerqr');
    }

    public static function getMenuName()
    {
        return __('Retirada de toner', 'tonerqr');
    }

    public static function getIcon()
    {
        return 'ti ti-droplet';
    }

    // ---- Direitos: qualquer um dos três direitos do plugin dá acesso à lista ----

    public static function canView()
    {
        return Profile::hasAnyRight();
    }

    public static function canCreate()
    {
        return Profile::hasRight(Profile::RIGHT_REQUEST);
    }

    public static function getMenuContent()
    {
        $menu = parent::getMenuContent();
        if (!$menu) {
            return $menu;
        }
        if (Profile::hasRight(Profile::RIGHT_MANAGE)) {
            $menu['links']['config'] = Config::getFormUrl(false);
            $menu['options']['report'] = [
                'title' => __('Relatório de consumo de toner', 'tonerqr'),
                'page'  => '/plugins/tonerqr/front/report.php',
                'icon'  => 'ti ti-chart-bar',
            ];
        }
        if (Profile::hasRight(Profile::RIGHT_DELIVER)) {
            $menu['options']['deliver'] = [
                'title' => __('Entrega de toner', 'tonerqr'),
                'page'  => '/plugins/tonerqr/front/deliver.php',
                'icon'  => 'ti ti-qrcode',
            ];
        }
        return $menu;
    }

    public function rawSearchOptions()
    {
        $tab = [];

        $tab[] = ['id' => 'common', 'name' => self::getTypeName(Session::getPluralNumber())];

        $tab[] = [
            'id'            => '1',
            'table'         => $this->getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '2',
            'table'         => $this->getTable(),
            'field'         => 'status',
            'name'          => __('Status'),
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '3',
            'table'         => 'glpi_users',
            'field'         => 'name',
            'linkfield'     => 'users_id',
            'name'          => __('Solicitante', 'tonerqr'),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '4',
            'table'         => 'glpi_printers',
            'field'         => 'name',
            'name'          => \Printer::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '5',
            'table'         => 'glpi_cartridgeitems',
            'field'         => 'name',
            'name'          => \CartridgeItem::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '6',
            'table'         => $this->getTable(),
            'field'         => 'date_creation',
            'name'          => __('Creation date'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '7',
            'table'         => $this->getTable(),
            'field'         => 'reserved_until',
            'name'          => __('Reserva válida até', 'tonerqr'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '8',
            'table'         => $this->getTable(),
            'field'         => 'delivered_at',
            'name'          => __('Entregue em', 'tonerqr'),
            'datatype'      => 'datetime',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '80',
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => \Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];

        return $tab;
    }

    /** Colunas exibidas por padrão na lista (preferência global, users_id = 0). */
    public static function installDisplayPreferences(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $rank = 1;
        foreach ([2, 3, 4, 5, 6, 7, 8] as $num) {
            $crit = ['itemtype' => self::class, 'num' => $num, 'users_id' => 0];
            if (!count($DB->request(['FROM' => 'glpi_displaypreferences', 'WHERE' => $crit]))) {
                $DB->insert('glpi_displaypreferences', $crit + ['rank' => $rank]);
            }
            $rank++;
        }
    }

    public static function uninstallDisplayPreferences(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete('glpi_displaypreferences', ['itemtype' => self::class]);
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            return self::getStatusLabel((string) $values[$field]);
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            $options['display'] = false;
            return \Dropdown::showFromArray($name, self::getStatusLabels(), [
                'value'   => $values[$field] ?? '',
                'display' => false,
            ]);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /** @return string[] */
    public static function getStatuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_DELIVERED,
            self::STATUS_CANCELLED,
            self::STATUS_EXPIRED,
        ];
    }

    /** @return array<string,string> estado => rótulo traduzido */
    public static function getStatusLabels(): array
    {
        return [
            self::STATUS_PENDING   => __('Aguardando retirada', 'tonerqr'),
            self::STATUS_DELIVERED => __('Entregue', 'tonerqr'),
            self::STATUS_CANCELLED => __('Cancelada', 'tonerqr'),
            self::STATUS_EXPIRED   => __('Expirada', 'tonerqr'),
        ];
    }

    public static function getStatusLabel(string $status): string
    {
        return self::getStatusLabels()[$status] ?? $status;
    }

    public static function isValidStatus(string $status): bool
    {
        return in_array($status, self::getStatuses(), true);
    }

    // ---- Regras de negócio (RN01 a RN05, RN09, RN10) -------------------------

    public static function now(?int $offsetSeconds = 0): string
    {
        return date('Y-m-d H:i:s', time() + (int) $offsetSeconds);
    }

    /** Dono da requisição com direito "requisitar", ou gestor (RN09). */
    public static function canActOn(array $fields, int $users_id): bool
    {
        if (Profile::hasRight(Profile::RIGHT_MANAGE)) {
            // gestor de uma entidade não age em requisição de outra
            return Session::haveAccessToEntity((int) ($fields['entities_id'] ?? 0));
        }
        return (int) ($fields['users_id'] ?? 0) === $users_id && Profile::hasRight(Profile::RIGHT_REQUEST);
    }

    public function canViewItem()
    {
        if (!parent::canViewItem()) {
            return false;
        }
        if (Profile::hasRight(Profile::RIGHT_DELIVER) || Profile::hasRight(Profile::RIGHT_MANAGE)) {
            return true;
        }
        return (int) ($this->fields['users_id'] ?? 0) === (int) Session::getLoginUserID();
    }

    /**
     * Cria a requisição, reserva uma unidade e emite o primeiro QR.
     * A checagem de saldo e a gravação ficam sob GET_LOCK por modelo de toner, para que
     * duas requisições simultâneas não reservem a mesma última unidade.
     *
     * @return array{ok:bool,id:int,errors:string[],qr:?array}
     */
    public static function createFor(
        int $users_id,
        int $printers_id,
        int $cartridgeitems_id,
        string $comment = '',
        bool $checkEntities = true
    ): array {
        /** @var \DBmysql $DB */
        global $DB;

        $result = ['ok' => false, 'id' => 0, 'errors' => [], 'qr' => null];

        $printer = new \Printer();
        if (
            !$printer->getFromDB($printers_id)
            || !empty($printer->fields['is_deleted'])
            || !empty($printer->fields['is_template'])
        ) {
            $result['errors'][] = __('Impressora inválida.', 'tonerqr');
            return $result;
        }
        $entity = (int) $printer->fields['entities_id'];
        if ($checkEntities && !Session::haveAccessToEntity($entity)) {
            $result['errors'][] = __('Você não tem acesso a esta impressora.', 'tonerqr');
            return $result;
        }
        if (!in_array($cartridgeitems_id, StockService::getCompatibleCartridgeItemIds($printers_id), true)) {
            $result['errors'][] = __('Este toner não é compatível com a impressora escolhida.', 'tonerqr');
            return $result;
        }

        $lock = 'tonerqr_toner_' . $cartridgeitems_id;
        $got  = $DB->doQuery("SELECT GET_LOCK('" . $lock . "', 10) AS l")->fetch_assoc();
        if ((int) ($got['l'] ?? 0) !== 1) {
            $result['errors'][] = __('O sistema está ocupado. Tente novamente em instantes.', 'tonerqr');
            return $result;
        }

        try {
            $now = self::now();

            // RN03: uma requisição pendente por usuário, impressora e toner
            $dup = $DB->request([
                'COUNT' => 'cpt',
                'FROM'  => self::getTable(),
                'WHERE' => [
                    'users_id'          => $users_id,
                    'printers_id'       => $printers_id,
                    'cartridgeitems_id' => $cartridgeitems_id,
                    'status'            => self::STATUS_PENDING,
                    'reserved_until'    => ['>', $now],
                ],
            ])->current();
            if ((int) $dup['cpt'] > 0) {
                $result['errors'][] = __('Você já tem uma requisição pendente para esta impressora e este toner.', 'tonerqr');
                return $result;
            }

            // RN01/RN02: precisa haver saldo disponível
            if (StockService::getAvailable($cartridgeitems_id, $now) < 1) {
                $result['errors'][] = __('Não há saldo disponível deste toner.', 'tonerqr');
                return $result;
            }

            $request = new self();
            $id = $request->add([
                'entities_id'       => $entity,
                'users_id'          => $users_id,
                'printers_id'       => $printers_id,
                'cartridgeitems_id' => $cartridgeitems_id,
                'status'            => self::STATUS_PENDING,
                'reserved_until'    => self::now(Config::getReservationHours() * 3600),
                'comment'           => $comment,
            ]);
        } finally {
            $DB->doQuery("SELECT RELEASE_LOCK('" . $lock . "')");
        }

        if (!$id) {
            $result['errors'][] = __('Não foi possível gravar a requisição.', 'tonerqr');
            return $result;
        }

        RequestLog::log((int) $id, RequestLog::ACTION_CREATED, [
            'printers_id'       => $printers_id,
            'cartridgeitems_id' => $cartridgeitems_id,
        ], $users_id);

        $result['ok'] = true;
        $result['id'] = (int) $id;
        $result['qr'] = self::issueQr((int) $id, $users_id);

        return $result;
    }

    /**
     * Emite um novo token (o anterior deixa de valer, pois o hash é substituído).
     * A validade do QR nunca passa do fim da reserva (RN04). O token em claro só existe
     * na resposta e na sessão do solicitante, nunca no banco nem no log.
     *
     * @return array{payload:string,url:string,qr:string,expires_at:string}
     */
    public static function issueQr(int $id, int $users_id): array
    {
        $request = new self();
        if (!$request->getFromDB($id)) {
            throw new \RuntimeException('Requisição inexistente: ' . $id);
        }

        $reserved  = strtotime((string) $request->fields['reserved_until']);
        $expiresTs = min(time() + Config::getTokenTtlMinutes() * 60, (int) $reserved);
        $expiresAt = date('Y-m-d H:i:s', $expiresTs);

        $token = TokenService::generateToken();
        $request->update([
            'id'               => $id,
            'token_hash'       => TokenService::hashToken($token),
            'token_expires_at' => $expiresAt,
        ]);

        $payload = TokenService::buildPayload(Config::getHmacSecret(), $id, $token, $expiresAt);
        $url     = QrService::buildDeliverUrl($payload);

        RequestLog::log($id, RequestLog::ACTION_QR_ISSUED, ['expires_at' => $expiresAt], $users_id);

        $_SESSION['plugin_tonerqr_qr'][$id] = ['url' => $url, 'expires_at' => $expiresAt];

        return [
            'payload'    => $payload,
            'url'        => $url,
            'qr'         => QrService::renderDataUri($url),
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * RN04: novo QR enquanto a reserva estiver válida, sem perder a reserva.
     *
     * @return array{ok:bool,errors:string[],qr:?array}
     */
    public static function reissueQr(int $id, int $users_id): array
    {
        $result  = ['ok' => false, 'errors' => [], 'qr' => null];
        $request = new self();
        if (!$request->getFromDB($id) || !self::canActOn($request->fields, $users_id)) {
            $result['errors'][] = __('Requisição não encontrada.', 'tonerqr');
            return $result;
        }
        if ($request->fields['status'] !== self::STATUS_PENDING) {
            $result['errors'][] = __('Só é possível gerar novo QR para requisição pendente.', 'tonerqr');
            return $result;
        }
        if (strtotime((string) $request->fields['reserved_until']) <= time()) {
            $result['errors'][] = __('A reserva venceu. Faça uma nova requisição.', 'tonerqr');
            return $result;
        }

        $result['qr'] = self::issueQr($id, $users_id);
        $result['ok'] = true;
        return $result;
    }

    /**
     * RN09: cancela enquanto estiver pendente; a unidade volta ao saldo disponível.
     *
     * @return array{ok:bool,errors:string[]}
     */
    public static function cancelRequest(int $id, int $users_id): array
    {
        $result  = ['ok' => false, 'errors' => []];
        $request = new self();
        if (!$request->getFromDB($id) || !self::canActOn($request->fields, $users_id)) {
            $result['errors'][] = __('Requisição não encontrada.', 'tonerqr');
            return $result;
        }
        if ($request->fields['status'] !== self::STATUS_PENDING) {
            $result['errors'][] = __('Só é possível cancelar requisição pendente.', 'tonerqr');
            return $result;
        }

        // O token permanece gravado: assim a leitura de um QR cancelado mostra "cancelada"
        // (e não "inválido"); o estado, e não o token, é o que bloqueia a entrega.
        $request->update([
            'id'     => $id,
            'status' => self::STATUS_CANCELLED,
        ]);
        RequestLog::log($id, RequestLog::ACTION_CANCELLED, [], $users_id);
        unset($_SESSION['plugin_tonerqr_qr'][$id]);

        $result['ok'] = true;
        return $result;
    }

    // ---- Entrega (RN06, RN07, RN08) -------------------------------------------

    /**
     * Avalia o conteúdo lido do QR SEM alterar nada. Usado pela tela (GET) e, de novo, dentro da
     * transação de entrega com a linha já travada.
     *
     * Ordem: permissão, assinatura/token, estado (entregue, cancelada, expirada), validade do QR,
     * solicitante igual ao almoxarife, saldo físico. O estado vem antes da validade para que um QR
     * já entregue continue mostrando "já entregue" (RN08) mesmo depois de vencido.
     *
     * @param array|null $lockedRow linha já lida com FOR UPDATE (na transação)
     *
     * @return array{state:string,row:?array,reason:?string}
     */
    public static function inspectQr(string $payload, int $users_id, bool $checkAccess = true, ?array $lockedRow = null): array
    {
        $out = ['state' => self::STATE_INVALID, 'row' => null, 'reason' => null];

        if ($checkAccess && !Profile::hasRight(Profile::RIGHT_DELIVER)) {
            $out['state']  = self::STATE_NO_PERMISSION;
            $out['reason'] = 'no_permission';
            return $out;
        }

        $parts = TokenService::parsePayload($payload);
        if ($parts === null) {
            $out['reason'] = TokenService::MALFORMED;
            return $out;
        }

        $row = $lockedRow;
        if ($row === null) {
            $req = new self();
            $row = $req->getFromDB($parts['id']) ? $req->fields : null;
        }

        $verdict = TokenService::verify(Config::getHmacSecret(), $payload, $row);
        if ($verdict !== TokenService::OK && $verdict !== TokenService::EXPIRED) {
            $out['reason'] = $verdict; // malformed, unknown, bad_signature, bad_token
            return $out;
        }

        // A partir daqui a assinatura é válida: a linha é legítima.
        $out['row'] = $row;

        if ($checkAccess && !Session::haveAccessToEntity((int) $row['entities_id'])) {
            $out['state']  = self::STATE_NO_PERMISSION;
            $out['reason'] = 'entity';
            return $out;
        }

        switch ($row['status']) {
            case self::STATUS_DELIVERED:
                $out['state'] = self::STATE_ALREADY_DELIVERED;
                return $out;
            case self::STATUS_CANCELLED:
                $out['state'] = self::STATE_CANCELLED;
                return $out;
            case self::STATUS_EXPIRED:
                $out['state'] = self::STATE_RESERVATION_EXPIRED;
                return $out;
        }

        if (strtotime((string) $row['reserved_until']) <= time()) {
            $out['state'] = self::STATE_RESERVATION_EXPIRED;
            return $out;
        }
        if ($verdict === TokenService::EXPIRED) {
            $out['state'] = self::STATE_QR_EXPIRED;
            return $out;
        }
        // RN06: o solicitante não confirma a própria requisição
        if ((int) $row['users_id'] === $users_id) {
            $out['state'] = self::STATE_SAME_USER;
            return $out;
        }
        if (StockService::getPhysicalStock((int) $row['cartridgeitems_id']) < 1) {
            $out['state'] = self::STATE_NO_STOCK;
            return $out;
        }

        $out['state'] = self::STATE_READY;
        return $out;
    }

    /** Leitura (GET): avalia e registra tentativa que não resultou em entrega possível (RN10). */
    public static function scan(string $payload, int $users_id, bool $checkAccess = true): array
    {
        if (self::isBlocked($users_id)) {
            return ['state' => self::STATE_BLOCKED, 'row' => null, 'reason' => 'blocked'];
        }
        $res = self::inspectQr($payload, $users_id, $checkAccess);
        if ($res['state'] !== self::STATE_READY) {
            self::logScanFailure($res, $users_id);
        }
        return $res;
    }

    private static function logScanFailure(array $res, int $users_id): void
    {
        // O id da requisição só é usado quando a assinatura foi validada (row preenchida).
        RequestLog::log(
            $res['row'] !== null ? (int) $res['row']['id'] : 0,
            RequestLog::ACTION_SCAN_FAILED,
            ['state' => $res['state'], 'reason' => $res['reason']],
            $users_id
        );
        if ($res['state'] === self::STATE_INVALID) {
            self::applyLockout($users_id);
        }
    }

    /** O usuário está no período de bloqueio por leituras inválidas? */
    public static function isBlocked(int $users_id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;
        if ($users_id <= 0) {
            return false;
        }
        $n = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => RequestLog::getTable(),
            'WHERE' => [
                'action'        => RequestLog::ACTION_BLOCKED,
                'users_id'      => $users_id,
                'date_creation' => ['>', self::now(-self::LOCK_DURATION)],
            ],
        ])->current();
        return (int) ($n['cpt'] ?? 0) > 0;
    }

    /** Após LOCK_THRESHOLD leituras inválidas na janela (desde o último bloqueio), bloqueia e registra. */
    private static function applyLockout(int $users_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;
        if ($users_id <= 0) {
            return;
        }
        $last = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => RequestLog::getTable(),
            'WHERE'  => ['action' => RequestLog::ACTION_BLOCKED, 'users_id' => $users_id],
            'ORDER'  => 'id DESC',
            'LIMIT'  => 1,
        ])->current();

        $n = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => RequestLog::getTable(),
            'WHERE' => [
                'action'        => RequestLog::ACTION_SCAN_FAILED,
                'users_id'      => $users_id,
                'details'       => ['LIKE', '%"state":"' . self::STATE_INVALID . '"%'],
                'date_creation' => ['>', self::now(-self::LOCK_WINDOW)],
                'id'            => ['>', (int) ($last['id'] ?? 0)],
            ],
        ])->current();

        if ((int) ($n['cpt'] ?? 0) >= self::LOCK_THRESHOLD) {
            RequestLog::log(0, RequestLog::ACTION_BLOCKED, [
                'invalid_reads' => (int) $n['cpt'],
                'minutes'       => (int) (self::LOCK_DURATION / 60),
            ], $users_id);
        }
    }

    /**
     * RN05: marca como expiradas as requisições pendentes cuja reserva venceu (o saldo volta ao
     * disponível). A atualização é condicional ao status, então não disputa com uma entrega em curso:
     * se a entrega ganhar a linha, esta atualização não encontra mais "pending".
     *
     * @return int quantidade expirada
     */
    public static function expireDue(): int
    {
        /** @var \DBmysql $DB */
        global $DB;
        $now   = self::now();
        $count = 0;
        $ids   = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['status' => self::STATUS_PENDING, 'reserved_until' => ['<=', $now]],
        ]) as $row) {
            $ids[] = (int) $row['id'];
        }
        foreach ($ids as $id) {
            $DB->update(
                self::getTable(),
                ['status' => self::STATUS_EXPIRED, 'date_mod' => $now],
                ['id' => $id, 'status' => self::STATUS_PENDING, 'reserved_until' => ['<=', $now]]
            );
            if ($DB->affectedRows() > 0) {
                RequestLog::log($id, RequestLog::ACTION_EXPIRED, [], 0, null);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Confirma a entrega em UMA transação (RN07):
     *   trava do toner (serializa entregas do mesmo modelo) -> BEGIN -> SELECT ... FOR UPDATE na
     *   requisição -> revalida tudo com a linha travada -> Cartridge::install() (baixa o estoque e
     *   vincula à impressora) -> marca entregue -> log -> COMMIT.
     * Qualquer falha desfaz tudo. Chamada só por POST com CSRF (a leitura GET nunca chega aqui).
     *
     * @return array{ok:bool,state:string,row:?array,cartridges_id:int}
     */
    public static function deliver(string $payload, int $users_id, bool $checkAccess = true, bool $emptyReturned = false): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $fail = static fn (string $state, ?array $row = null): array
            => ['ok' => false, 'state' => $state, 'row' => $row, 'cartridges_id' => 0];

        if (self::isBlocked($users_id)) {
            return $fail(self::STATE_BLOCKED);
        }

        // 1) avaliação sem trava, só para descobrir qual toner travar
        $pre = self::inspectQr($payload, $users_id, $checkAccess);
        if ($pre['state'] !== self::STATE_READY) {
            self::logScanFailure($pre, $users_id);
            return $fail($pre['state'], $pre['row']);
        }
        // Troca obrigatória: quem retira um toner novo deixa um vazio do mesmo modelo.
        if (!$emptyReturned) {
            return $fail(self::STATE_EMPTY_REQUIRED, $pre['row']);
        }
        $id  = (int) $pre['row']['id'];
        $cid = (int) $pre['row']['cartridgeitems_id'];

        $lock = 'tonerqr_toner_' . $cid;
        $got  = $DB->doQuery("SELECT GET_LOCK('" . $lock . "', 10) AS l")->fetch_assoc();
        if ((int) ($got['l'] ?? 0) !== 1) {
            return $fail(self::STATE_ERROR, $pre['row']);
        }

        // Já dentro de uma transação (ex.: testes): usa savepoint em vez de abrir outra.
        $nested = $DB->inTransaction();
        if ($nested) {
            $DB->setSavepoint('tonerqr_deliver');
        } else {
            $DB->beginTransaction();
        }
        $rollback = static function () use ($DB, $nested): void {
            $nested ? $DB->rollBack('tonerqr_deliver') : $DB->rollBack();
        };

        try {
            // 2) trava a linha da requisição (tabela do plugin) e revalida com ela
            $locked = $DB->doQuery(
                'SELECT * FROM `' . self::getTable() . '` WHERE `id` = ' . $id . ' FOR UPDATE'
            )->fetch_assoc();
            $again = self::inspectQr($payload, $users_id, $checkAccess, $locked ?: null);
            if ($again['state'] !== self::STATE_READY) {
                $rollback();
                self::logScanFailure($again, $users_id);
                return $fail($again['state'], $again['row']);
            }

            // 3) baixa o estoque pelo módulo nativo e descobre qual cartucho foi consumido
            $before = self::getUnusedCartridgeIds($cid);
            $cartridge = new \Cartridge();
            if (!$cartridge->install((int) $locked['printers_id'], $cid)) {
                $rollback();
                self::logScanFailure(
                    ['state' => self::STATE_NO_STOCK, 'row' => $locked, 'reason' => 'install_failed'],
                    $users_id
                );
                return $fail(self::STATE_NO_STOCK, $locked);
            }
            $consumed = array_values(array_diff($before, self::getUnusedCartridgeIds($cid)));
            $cartridges_id = $consumed[0] ?? 0;

            // 3b) o vazio deixado vira "Gasto" (aguardando recarga): dá baixa no cartucho do mesmo
            // modelo que estava em uso nesta impressora (o mais antigo).
            $emptyId = self::markEmptyReturned((int) $locked['printers_id'], $cid, $cartridges_id);

            // 4) marca como entregue (token e hash permanecem para o RN08)
            $request = new self();
            $ok = $request->update([
                'id'            => $id,
                'status'        => self::STATUS_DELIVERED,
                'delivered_by'  => $users_id,
                'delivered_at'  => self::now(),
                'cartridges_id' => $cartridges_id,
            ]);
            if (!$ok) {
                $rollback();
                return $fail(self::STATE_ERROR, $locked);
            }

            RequestLog::log($id, RequestLog::ACTION_DELIVERED, [
                'printers_id'       => (int) $locked['printers_id'],
                'cartridgeitems_id' => $cid,
                'cartridges_id'     => $cartridges_id,
                'empty_returned'    => true,
                'empty_cartridges_id' => $emptyId,
            ], $users_id);

            if (!$nested) {
                $DB->commit();
            }
        } catch (\Throwable $e) {
            if ($DB->inTransaction()) {
                $rollback();
            }
            \Toolbox::logInFile('tonerqr', 'Falha na entrega #' . $id . ': ' . $e->getMessage() . "\n");
            return $fail(self::STATE_ERROR, $pre['row']);
        } finally {
            $DB->doQuery("SELECT RELEASE_LOCK('" . $lock . "')");
        }

        return ['ok' => true, 'state' => self::STATE_ALREADY_DELIVERED, 'row' => $locked, 'cartridges_id' => $cartridges_id];
    }

    /**
     * Dá baixa (Gasto) no cartucho do modelo em uso na impressora, exceto o recém-instalado.
     *
     * @return int id do cartucho marcado como gasto; 0 se o GLPI não tinha um em uso nesta impressora
     */
    private static function markEmptyReturned(int $printers_id, int $cartridgeitems_id, int $newId): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => \Cartridge::getTable(),
            'WHERE'  => [
                'cartridgeitems_id' => $cartridgeitems_id,
                'printers_id'       => $printers_id,
                'date_out'          => null,
                'NOT'               => ['date_use' => null],
                ['id' => ['<>', $newId]],
            ],
            'ORDER'  => ['date_use ASC', 'id ASC'],
            'LIMIT'  => 1,
        ])->current();

        if (!$row) {
            return 0;
        }
        $old = new \Cartridge();
        return $old->uninstall((int) $row['id']) ? (int) $row['id'] : 0;
    }

    /** @return int[] ids de cartuchos novos (sem data de uso) do modelo */
    private static function getUnusedCartridgeIds(int $cartridgeitems_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => \Cartridge::getTable(),
            'WHERE'  => ['cartridgeitems_id' => $cartridgeitems_id, 'date_use' => null],
        ]) as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }
}
