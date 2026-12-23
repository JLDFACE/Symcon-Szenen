<?php

declare(strict_types=1);

class SzenenEditor extends IPSModule
{
    private const WEBHOOK_CONTROL_GUID = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';

    // Ablaufplan-Aktionen, die reine Wert-Zuweisungen sind
    private const ACTION_SET_VALUE = '{46B65CA6-3098-4982-9A6C-B89DADBB0A96}'; // "Auf Wert schalten" (VALUE)
    private const ACTION_DIM       = '{F25466DC-917D-4D81-979F-82494B559340}'; // "Auf Prozentwert dimmen" (PERCENT_VALUE)
    private const ACTION_SWITCH    = '{FCE37F48-DA3F-45DD-AC77-71343792CC2D}'; // "Schalten" bei Bool mit Profil (VALUE)
    // "Switch to Value" für Integer/Float mit Darstellung (z. B. Farbtemperatur) bzw. Farbe (~HexColor), je VALUE
    private const ACTION_SET_VALUE_PRESENTATION = '{A4C53C8D-795E-403A-9EEC-CC0D71E89A20}';
    private const ACTION_SET_COLOR              = '{07DEB4D2-D32C-4226-8371-E8CD1A507D99}';
    private const VALUE_ACTIONS = [
        self::ACTION_SET_VALUE, self::ACTION_SWITCH, self::ACTION_SET_VALUE_PRESENTATION, self::ACTION_SET_COLOR
    ];

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('HookName', 'szenen');
        $this->RegisterPropertyString('PIN', '');
        // Schlüssel für Fremdsysteme: Header "X-API-Key: <Key>" oder "Authorization: Bearer <Key>" (nur /api/…)
        $this->RegisterPropertyString('ApiKey', '');

        // Freigabeliste: Geräte, die der Kunde selbst in Szenen aufnehmen und wieder herausnehmen darf.
        // [{ "Group": "Licht", "Label": "Theke", "VariableID": 19083, "SwitchID": 24397 }, ...]
        // Label = Name wie in der Visu; SwitchID optional (An/Aus zum Dimmwert, z. B. KNX-E/A).
        $this->RegisterPropertyString('Catalog', '[]');
        $this->RegisterPropertyString('ContactHint',
            'Für neue Szenen oder weitere Anpassungen wenden Sie sich bitte an FACE: 02572 93240 · info@face-gmbh.com');

        // Zeitautomatiken des Kunden: [{ id, name, scene, time "HH:MM", days [1..7, 1 = Montag], active }]
        $this->RegisterAttributeString('Schedules', '[]');
        $this->RegisterAttributeString('ScheduleLast', '{}');
        $this->RegisterTimer('ScheduleTick', 0, 'FSE_RunSchedules($_IPS[\'TARGET\']);');

        // Szenen: [{ "Scene": "Kochen", "PlanID": 55725 }, ...] — PlanID ist ein Ablaufplan (ScriptType 1)
        $this->RegisterPropertyString('Plans', '[]');

        // Optional: Raumteilung für Szenen "Szene · Teil" (Trennwände als Grundriss, gekoppelte Räume ausblenden).
        // { "part": "Trennwände", "openValue": true,
        //   "rooms": [{ "name": "Raum 1", "col": 0, "row": 0 }, ...],            Reihenfolge = Führungsrang
        //   "walls": [{ "variableId": 12345, "rooms": ["Raum 1", "Raum 2"] }, ...] }
        $this->RegisterPropertyString('Partitions', '');

        // Speichermodus wie im SKUZ: Variablen "Szene" + "Speichermodus" für die Visu.
        // Im Speichermodus speichert ein Szenenaufruf den Ist-Zustand, statt die Szene abzurufen.
        $this->RegisterPropertyBoolean('VisuVariables', false);
        $this->RegisterPropertyInteger('SaveModeTimeout', 20);
        $this->RegisterTimer('SaveModeReset', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'SaveMode\', false);');

        // Vom Kunden aus der Szene genommene Aktionen: { "<Szene>": { "<varID>": <action-json> } }
        $this->RegisterAttributeString('DisabledActions', '{}');
    }

    public function Destroy()
    {
        // Instanz wird gelöscht -> Hook austragen (per TargetID, Properties sind hier ggf. weg)
        if (!IPS_InstanceExists($this->InstanceID)) {
            $this->UnregisterHookByTarget();
            // Profil nur beim echten Löschen entfernen – Destroy() läuft auch bei jedem Modul-Update
            if (IPS_VariableProfileExists($this->SceneProfile())) {
                IPS_DeleteVariableProfile($this->SceneProfile());
            }
        }
        parent::Destroy();
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->MaintainVisuVariables();
        // 20 s: jede Minute wird sicher zweimal geprüft, eine Zeitautomatik fällt nie durch
        $this->SetTimerInterval('ScheduleTick', 20000);

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            $this->RegisterMessage(0, IPS_KERNELSTARTED);
            return;
        }
        $this->RegisterHook('/hook/' . $this->ReadPropertyString('HookName'));
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->RegisterHook('/hook/' . $this->ReadPropertyString('HookName'));
        }
    }

    /**
     * Szene abrufen: führt den hinterlegten Ablaufplan aus (inkl. Kundenwerten).
     * FSE_CallScene(12345, 'Kochen');
     */
    public function CallScene(string $SceneName): bool
    {
        $planID = $this->GetPlanID($SceneName);
        if ($planID === 0) {
            $this->SendDebug('CallScene', 'Kein Ablaufplan für ' . $SceneName, 0);
            return false;
        }
        $this->ShowActiveScene($SceneName);
        return IPS_RunScript($planID);
    }

    /**
     * Ist-Zustand in die Szene übernehmen (SKUZ-Prinzip: Licht einstellen, dann speichern).
     * Liest die aktuellen Werte aller Ziele des Ablaufplans und schreibt sie zurück;
     * geparkte (abgewählte) Ziele bleiben geparkt.
     * FSE_SaveCurrent(12345, 'Kochen');
     */
    public function SaveCurrent(string $SceneName): bool
    {
        $planID = $this->GetPlanID($SceneName);
        if ($planID === 0) {
            $this->SendDebug('SaveCurrent', 'Kein Ablaufplan für ' . $SceneName, 0);
            return false;
        }
        $stashAll = json_decode($this->ReadAttributeString('DisabledActions'), true);
        $parked   = array_map('intval', array_keys($stashAll[$SceneName] ?? []));

        $err = $this->SaveToPlan($SceneName, $this->CurrentValues($planID), $parked);
        if ($err !== '') {
            $this->SendDebug('SaveCurrent', $err, 0);
            return false;
        }
        $this->ShowActiveScene($SceneName);
        return true;
    }

    /**
     * Zeitautomatiken prüfen (Timer alle 20 s): fällige, aktive Einträge rufen ihre Szene ab.
     * Je Eintrag und Minute höchstens einmal.
     */
    public function RunSchedules(): void
    {
        $now   = time();
        $hm    = date('H:i', $now);
        $dow   = (int)date('N', $now);
        $stamp = date('Y-m-d H:i', $now);
        $last  = json_decode($this->ReadAttributeString('ScheduleLast'), true) ?: [];
        $fired = false;
        foreach ($this->GetScheduleList() as $s) {
            if (!$s['active'] || $s['time'] !== $hm || !in_array($dow, $s['days'], true)) {
                continue;
            }
            if (($last[$s['id']] ?? '') === $stamp) {
                continue;
            }
            $last[$s['id']] = $stamp;
            $fired = true;
            $ok = $this->CallScene($s['scene']);
            $this->SendDebug('Zeitautomatik', $s['name'] . ' -> ' . $s['scene'] . ($ok ? '' : ' (Szene fehlt)'), 0);
        }
        if ($fired) {
            // nur noch existierende Einträge merken
            $ids  = array_column($this->GetScheduleList(), 'id');
            $last = array_intersect_key($last, array_flip($ids));
            $this->WriteAttributeString('ScheduleLast', json_encode($last));
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'Scene':
                $names = $this->SceneNames();
                $name  = $names[(int)$Value - 1] ?? '';
                if ($name === '') {
                    throw new Exception('Unbekannte Szene ' . $Value);
                }
                if ($this->GetValue('SaveMode')) {
                    $this->SaveCurrent($name);
                    $this->RequestAction('SaveMode', false); // nach dem Speichern sofort wieder scharf = aus
                } else {
                    $this->CallScene($name);
                }
                break;

            case 'SaveMode':
                $this->SetValue('SaveMode', (bool)$Value);
                $timeout = $this->ReadPropertyInteger('SaveModeTimeout');
                $this->SetTimerInterval('SaveModeReset', $Value && $timeout > 0 ? $timeout * 1000 : 0);
                break;

            default:
                throw new Exception('Ungültiger Ident ' . $Ident);
        }
    }

    protected function ProcessHookData()
    {
        $base  = '/hook/' . $this->ReadPropertyString('HookName');
        $path  = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $route = trim(substr($path, strlen($base)), '/');
        $method = $_SERVER['REQUEST_METHOD'];

        if (!$this->CheckAuth(strncmp($route, 'api/', 4) === 0)) {
            header('WWW-Authenticate: Basic realm="Szenen-Editor"');
            http_response_code(401);
            echo 'Anmeldung erforderlich';
            return;
        }

        if ($route === '' && $method === 'GET') {
            header('Content-Type: text/html; charset=utf-8');
            readfile(__DIR__ . '/webui/index.html');
            return;
        }

        if ($route === 'api/config' && $method === 'GET') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($this->BuildConfig(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }

        if ($route === 'api/save' && $method === 'POST') {
            $body = json_decode(file_get_contents('php://input'), true);
            header('Content-Type: application/json; charset=utf-8');
            if (!is_array($body) || !isset($body['scene'], $body['values'])) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'scene/values fehlen']);
                return;
            }
            $err = $this->SaveToPlan(
                (string)$body['scene'],
                (array)$body['values'],
                array_map('intval', (array)($body['disabled'] ?? []))
            );
            echo json_encode($err === '' ? ['ok' => true] : ['ok' => false, 'error' => $err]);
            return;
        }

        if ($route === 'api/current' && $method === 'GET') {
            // Ist-Werte der Ziele einer Szene, in Editor-Einheiten (Dimmer in %)
            header('Content-Type: application/json; charset=utf-8');
            $planID = $this->GetPlanID((string)($_GET['scene'] ?? ''));
            echo json_encode(['ok' => $planID !== 0, 'values' => (object)$this->CurrentValues($planID)]);
            return;
        }

        if ($route === 'api/test' && $method === 'POST') {
            $body = json_decode(file_get_contents('php://input'), true);
            header('Content-Type: application/json; charset=utf-8');
            if (!is_array($body) || !isset($body['scene'], $body['values'])) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'scene/values fehlen']);
                return;
            }
            // Live anzeigen ohne zu speichern: nur Variablen, die im Plan der Szene vorkommen
            $allowed = $this->CollectPlanTargets($this->GetPlanID((string)$body['scene']));
            $ok = true;
            foreach ((array)$body['values'] as $varID => $value) {
                if (isset($allowed[(int)$varID])) {
                    $ok = $this->ApplyValue((int)$varID, $value) && $ok;
                }
            }
            echo json_encode(['ok' => $ok]);
            return;
        }

        if ($route === 'api/call' && $method === 'POST') {
            $body = json_decode(file_get_contents('php://input'), true);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => $this->CallScene((string)($body['scene'] ?? ''))]);
            return;
        }

        // ---- Geräte aus der Freigabeliste in eine Szene aufnehmen / herausnehmen
        if ($route === 'api/add' && $method === 'POST') {
            $body = $this->JsonBody();
            $err = $this->AddToScene((string)($body['scene'] ?? ''), (int)($body['variableId'] ?? 0), $body['value'] ?? null);
            $this->JsonOut($err === '' ? ['ok' => true] : ['ok' => false, 'error' => $err], $err === '' ? 200 : 400);
            return;
        }
        if ($route === 'api/remove' && $method === 'POST') {
            $body = $this->JsonBody();
            $err = $this->RemoveFromScene((string)($body['scene'] ?? ''), (int)($body['variableId'] ?? 0));
            $this->JsonOut($err === '' ? ['ok' => true] : ['ok' => false, 'error' => $err], $err === '' ? 200 : 400);
            return;
        }
        if ($route === 'api/catalog' && $method === 'GET') {
            $this->JsonOut(['ok' => true, 'catalog' => $this->CatalogForClient()]);
            return;
        }
        if ($route === 'api/scenes' && $method === 'GET') {
            $this->JsonOut(['ok' => true, 'scenes' => $this->SceneNames()]);
            return;
        }

        // ---- Zeitautomatiken
        if ($route === 'api/schedules' && $method === 'GET') {
            $this->JsonOut(['ok' => true, 'schedules' => $this->GetScheduleList()]);
            return;
        }
        if ($route === 'api/schedules' && $method === 'POST') {
            $body = $this->JsonBody();
            $res = $this->SaveSchedule(is_array($body['schedule'] ?? null) ? $body['schedule'] : $body);
            $this->JsonOut($res, $res['ok'] ? 200 : 400);
            return;
        }
        if ($route === 'api/schedules/delete' && $method === 'POST') {
            $body = $this->JsonBody();
            $ok = $this->DeleteSchedule((string)($body['id'] ?? ''));
            $this->JsonOut($ok ? ['ok' => true] : ['ok' => false, 'error' => 'Zeitautomatik nicht gefunden'], $ok ? 200 : 404);
            return;
        }

        http_response_code(404);
        echo 'Nicht gefunden';
    }

    private function JsonBody(): array
    {
        $b = json_decode((string)file_get_contents('php://input'), true);
        return is_array($b) ? $b : [];
    }

    private function JsonOut(array $data, int $code = 200): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    // ---------------------------------------------------------------- intern

    /**
     * Zugang: Webseite per Basic-Auth (PIN), Schnittstelle zusätzlich per API-Key.
     * Ohne PIN und ohne Key ist alles offen (Altverhalten). PIN/Key niemals per SendDebug loggen!
     */
    private function CheckAuth(bool $apiRoute): bool
    {
        $pin = $this->ReadPropertyString('PIN');
        $key = $this->ReadPropertyString('ApiKey');
        if ($pin === '' && $key === '') {
            return true;
        }
        if ($apiRoute && $key !== '') {
            $given = (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
            $auth  = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
            if ($given === '' && stripos($auth, 'Bearer ') === 0) {
                $given = trim(substr($auth, 7));
            }
            if ($given !== '' && hash_equals($key, $given)) {
                return true;
            }
        }
        return $pin !== '' && isset($_SERVER['PHP_AUTH_PW']) && hash_equals($pin, (string)$_SERVER['PHP_AUTH_PW']);
    }

    // ------------------------------------------------------------ Freigabeliste

    /** Freigegebene Geräte: { varID: { group, label, role: "main"|"switch", main, switch } } — nur existierende Variablen. */
    private ?array $catalogCache = null;

    private function CatalogMap(): array
    {
        if ($this->catalogCache !== null) {
            return $this->catalogCache;
        }
        $map = [];
        foreach (json_decode($this->ReadPropertyString('Catalog'), true) ?: [] as $row) {
            $main = (int)($row['VariableID'] ?? 0);
            if ($main <= 0 || !IPS_VariableExists($main)) {
                continue;
            }
            $sw = (int)($row['SwitchID'] ?? 0);
            if ($sw > 0 && !IPS_VariableExists($sw)) {
                $sw = 0;
            }
            $label = trim((string)($row['Label'] ?? '')) ?: IPS_GetName($main);
            $group = trim((string)($row['Group'] ?? '')) ?: 'Weitere';
            $map[$main] = ['group' => $group, 'label' => $label, 'role' => 'main', 'main' => $main, 'switch' => $sw];
            if ($sw > 0 && !isset($map[$sw])) {
                $map[$sw] = ['group' => $group, 'label' => $label . ' an/aus', 'role' => 'switch', 'main' => $main, 'switch' => $sw];
            }
        }
        return $this->catalogCache = $map;
    }

    /** Freigabeliste fürs Frontend/API: [{ group, label, variableId }] in der Reihenfolge der Liste. */
    private function CatalogForClient(): array
    {
        $out = [];
        foreach ($this->CatalogMap() as $varID => $c) {
            if ($c['role'] === 'main') {
                $out[] = ['group' => $c['group'], 'label' => $c['label'], 'variableId' => $varID];
            }
        }
        return $out;
    }

    /** Eine Variable ist nur in eine Szene aufnehmbar, wenn sie schaltbar ist (sonst scheitert der Plan still). */
    private function IsSwitchable(int $varID): bool
    {
        $v = IPS_GetVariable($varID);
        return $v['VariableAction'] > 0 || $v['VariableCustomAction'] > 0;
    }

    /** Ablaufplan-Aktion für eine Variable bauen; $value in Editor-Einheiten (Dimmer in %). */
    private function BuildAction(int $varID, $value): array
    {
        $var     = IPS_GetVariable($varID);
        $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];
        $p       = ($profile !== '' && IPS_VariableProfileExists($profile)) ? IPS_GetVariableProfile($profile) : null;
        $id      = 'fse_' . $varID . '_' . substr(md5(uniqid('', true)), 0, 6);
        $type    = $var['VariableType'];

        if ($type === VARIABLETYPE_BOOLEAN) {
            return ['id' => $id, 'actionID' => $profile !== '' ? self::ACTION_SWITCH : self::ACTION_SET_VALUE,
                    'parameters' => ['TARGET' => $varID, 'VALUE' => (bool)$value]];
        }
        if (stripos($profile, 'HexColor') !== false) {
            return ['id' => $id, 'actionID' => self::ACTION_SET_COLOR, 'parameters' => ['TARGET' => $varID, 'VALUE' => (int)$value]];
        }
        $numeric = $type === VARIABLETYPE_INTEGER || $type === VARIABLETYPE_FLOAT;
        if ($numeric && $p !== null && count($p['Associations']) === 0 && $p['MaxValue'] > $p['MinValue']) {
            return ['id' => $id, 'actionID' => self::ACTION_DIM,
                    'parameters' => ['TARGET' => $varID, 'PERCENT_VALUE' => max(0, min(100, (int)round((float)$value)))]];
        }
        return ['id' => $id, 'actionID' => self::ACTION_SET_VALUE,
                'parameters' => ['TARGET' => $varID, 'VALUE' => $this->CastForVariable($varID, $value)]];
    }

    /** Startwert für ein neu aufgenommenes Gerät: Ist-Wert (Dimmer in %). */
    private function DefaultValue(int $varID, array $action)
    {
        $v = GetValue($varID);
        return $action['actionID'] === self::ACTION_DIM ? $this->ToPercent($varID, (float)$v) : $v;
    }

    /**
     * Gerät aus der Freigabeliste in eine Szene aufnehmen (samt zugehörigem An/Aus).
     * Ist es dort nur geparkt (abgewählt), wird es wieder aktiviert.
     */
    private function AddToScene(string $scene, int $varID, $value): string
    {
        $planID = $this->GetPlanID($scene);
        if ($planID === 0) {
            return 'Szene nicht gefunden';
        }
        $cat = $this->CatalogMap();
        if (!isset($cat[$varID]) || $cat[$varID]['role'] !== 'main') {
            return 'Dieses Gerät ist nicht freigegeben';
        }
        $plan = json_decode(IPS_GetScriptContent($planID), true);
        if (!is_array($plan) || !isset($plan['actions'])) {
            return 'Szene nicht lesbar';
        }
        $targets  = $this->CollectPlanTargets($planID);
        $stashAll = json_decode($this->ReadAttributeString('DisabledActions'), true) ?: [];
        $stash    = $stashAll[$scene] ?? [];

        $ids = array_filter([$varID, $cat[$varID]['switch']]);
        $added = 0;
        foreach ($ids as $id) {
            if (isset($targets[$id])) {
                continue; // schon in der Szene
            }
            if (!$this->IsSwitchable($id)) {
                return 'Gerät „' . $cat[$varID]['label'] . '“ ist nicht schaltbar';
            }
            if (isset($stash[(string)$id])) { // geparkt -> zurückholen
                $action = $stash[(string)$id];
                unset($stash[(string)$id]);
            } else {
                $action = $this->BuildAction($id, 0);
                $v = ($id === $varID && $value !== null) ? $value : $this->DefaultValue($id, $action);
                if ($id !== $varID && $value !== null && IPS_GetVariable($id)['VariableType'] === VARIABLETYPE_BOOLEAN) {
                    $v = (float)$value > 0; // An/Aus folgt dem Dimmwert
                }
                $action = $this->WithValue($action, $action['actionID'] === self::ACTION_DIM ? $v : $this->CastForVariable($id, $v));
            }
            $plan['actions'][] = $action;
            $added++;
        }
        if ($added === 0) {
            return 'Gerät ist schon in der Szene';
        }
        $stashAll[$scene] = $stash;
        $this->WriteAttributeString('DisabledActions', json_encode($stashAll));
        IPS_SetScriptContent($planID, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return '';
    }

    /** Gerät aus der Freigabeliste ganz aus einer Szene entfernen (samt An/Aus und Parkplatz). */
    private function RemoveFromScene(string $scene, int $varID): string
    {
        $planID = $this->GetPlanID($scene);
        if ($planID === 0) {
            return 'Szene nicht gefunden';
        }
        $cat = $this->CatalogMap();
        if (!isset($cat[$varID])) {
            return 'Dieses Gerät kann nur FACE aus der Szene entfernen';
        }
        $ids  = array_flip(array_filter([$cat[$varID]['main'], $cat[$varID]['switch']]));
        $plan = json_decode(IPS_GetScriptContent($planID), true);
        if (!is_array($plan) || !isset($plan['actions'])) {
            return 'Szene nicht lesbar';
        }
        $before = count($plan['actions']);
        // nur oberste Ebene: verschachtelte Bedingungen sind Ablauf-Logik von FACE
        $plan['actions'] = array_values(array_filter($plan['actions'], function ($a) use ($ids) {
            $info = $this->ValueActionInfo($a);
            return $info === null || !isset($ids[$info['target']]);
        }));
        $stashAll = json_decode($this->ReadAttributeString('DisabledActions'), true) ?: [];
        $parked = 0;
        foreach (array_keys($ids) as $id) {
            if (isset($stashAll[$scene][(string)$id])) {
                unset($stashAll[$scene][(string)$id]);
                $parked++;
            }
        }
        if ($before === count($plan['actions']) && $parked === 0) {
            return 'Gerät ist nicht in der Szene';
        }
        $this->WriteAttributeString('DisabledActions', json_encode($stashAll));
        IPS_SetScriptContent($planID, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return '';
    }

    // ------------------------------------------------------------ Zeitautomatiken

    /** Gespeicherte Zeitautomatiken, bereinigt. */
    private function GetScheduleList(): array
    {
        $out = [];
        foreach (json_decode($this->ReadAttributeString('Schedules'), true) ?: [] as $s) {
            if (!is_array($s) || !isset($s['id'])) {
                continue;
            }
            $out[] = [
                'id'     => (string)$s['id'],
                'name'   => (string)($s['name'] ?? ''),
                'scene'  => (string)($s['scene'] ?? ''),
                'time'   => (string)($s['time'] ?? ''),
                'days'   => array_values(array_map('intval', (array)($s['days'] ?? []))),
                'active' => (bool)($s['active'] ?? false)
            ];
        }
        return $out;
    }

    /** Zeitautomatik anlegen (ohne id) oder ändern. Liefert { ok, schedule } bzw. { ok:false, error }. */
    private function SaveSchedule(array $in): array
    {
        $name  = trim((string)($in['name'] ?? ''));
        $scene = (string)($in['scene'] ?? '');
        $time  = trim((string)($in['time'] ?? ''));
        $days  = array_values(array_unique(array_map('intval', (array)($in['days'] ?? []))));
        sort($days);
        if ($name === '' || mb_strlen($name) > 40) {
            return ['ok' => false, 'error' => 'Name fehlt oder ist zu lang (max. 40 Zeichen)'];
        }
        if ($this->GetPlanID($scene) === 0) {
            return ['ok' => false, 'error' => 'Szene nicht gefunden'];
        }
        if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
            return ['ok' => false, 'error' => 'Uhrzeit im Format HH:MM angeben'];
        }
        if (count($days) === 0 || min($days) < 1 || max($days) > 7) {
            return ['ok' => false, 'error' => 'Mindestens einen Wochentag wählen (1 = Montag … 7 = Sonntag)'];
        }
        $list = $this->GetScheduleList();
        $id   = trim((string)($in['id'] ?? ''));
        $s = ['id' => $id, 'name' => $name, 'scene' => $scene, 'time' => $time, 'days' => $days,
              'active' => array_key_exists('active', $in) ? (bool)$in['active'] : true];
        if ($id === '') {
            if (count($list) >= 50) {
                return ['ok' => false, 'error' => 'Höchstens 50 Zeitautomatiken'];
            }
            $s['id'] = 'z' . bin2hex(random_bytes(4));
            $list[] = $s;
        } else {
            $pos = array_search($id, array_column($list, 'id'), true);
            if ($pos === false) {
                return ['ok' => false, 'error' => 'Zeitautomatik nicht gefunden'];
            }
            $list[$pos] = $s;
        }
        $this->WriteAttributeString('Schedules', json_encode($list, JSON_UNESCAPED_UNICODE));
        return ['ok' => true, 'schedule' => $s];
    }

    private function DeleteSchedule(string $id): bool
    {
        $list = $this->GetScheduleList();
        $new  = array_values(array_filter($list, fn($s) => $s['id'] !== $id));
        if (count($new) === count($list)) {
            return false;
        }
        $this->WriteAttributeString('Schedules', json_encode($new, JSON_UNESCAPED_UNICODE));
        return true;
    }

    private function GetPlanID(string $scene): int
    {
        foreach (json_decode($this->ReadPropertyString('Plans'), true) as $row) {
            $name = $row['Scene'] !== '' ? $row['Scene'] : IPS_GetName((int)$row['PlanID']);
            if ($name === $scene && IPS_ScriptExists((int)$row['PlanID'])) {
                return (int)$row['PlanID'];
            }
        }
        return 0;
    }

    /** Szenennamen in der Reihenfolge der Liste – Position + 1 = Wert der Variable "Szene". */
    private function SceneNames(): array
    {
        $names = [];
        foreach (json_decode($this->ReadPropertyString('Plans'), true) as $row) {
            if (IPS_ScriptExists((int)$row['PlanID'])) {
                $names[] = $row['Scene'] !== '' ? $row['Scene'] : IPS_GetName((int)$row['PlanID']);
            }
        }
        return $names;
    }

    private function SceneProfile(): string
    {
        return 'FSE.Scenes.' . $this->InstanceID;
    }

    /** Visu-Variablen "Szene" und "Speichermodus" anlegen bzw. entfernen; Profil folgt der Szenenliste. */
    private function MaintainVisuVariables(): void
    {
        $profile = $this->SceneProfile();
        if (!$this->ReadPropertyBoolean('VisuVariables')) {
            $this->SetTimerInterval('SaveModeReset', 0);
            $this->UnregisterVariable('Scene');
            $this->UnregisterVariable('SaveMode');
            if (IPS_VariableProfileExists($profile)) {
                IPS_DeleteVariableProfile($profile);
            }
            return;
        }

        if (!IPS_VariableProfileExists($profile)) {
            IPS_CreateVariableProfile($profile, VARIABLETYPE_INTEGER);
        }
        foreach (IPS_GetVariableProfile($profile)['Associations'] as $a) {
            IPS_SetVariableProfileAssociation($profile, $a['Value'], '', '', -1); // alte Einträge leeren
        }
        $names = $this->SceneNames();
        IPS_SetVariableProfileValues($profile, 0, max(1, count($names)), 1);
        foreach ($names as $i => $name) {
            IPS_SetVariableProfileAssociation($profile, $i + 1, $name, '', -1);
        }

        $this->RegisterVariableInteger('Scene', 'Szene', $profile, 10);
        $this->EnableAction('Scene');
        $this->RegisterVariableBoolean('SaveMode', 'Speichermodus', '~Switch', 20);
        $this->EnableAction('SaveMode');
    }

    /** Rückmeldung: aktive Szene in der Visu-Variable zeigen (falls vorhanden). */
    private function ShowActiveScene(string $scene): void
    {
        if (!$this->ReadPropertyBoolean('VisuVariables') || @$this->GetIDForIdent('Scene') === false) {
            return;
        }
        $pos = array_search($scene, $this->SceneNames(), true);
        if ($pos !== false && $this->GetValue('Scene') !== $pos + 1) {
            $this->SetValue('Scene', $pos + 1);
        }
    }

    /** Ist-Werte aller eindeutigen Ziele eines Plans: { varID: Wert }, Dimmer als Prozent des Profilbereichs. */
    private function CurrentValues(int $planID): array
    {
        $values = [];
        foreach ($this->CollectPlanTargets($planID) as $varID => $info) {
            if ($info['count'] !== 1) {
                continue;
            }
            $value = GetValue($varID);
            if ($info['actionID'] === self::ACTION_DIM) {
                $value = $this->ToPercent($varID, (float)$value);
            }
            $values[(string)$varID] = $value;
        }
        return $values;
    }

    /** Variablenwert in Prozent umrechnen (wie die Aktion "Auf Prozentwert dimmen" es erwartet). */
    private function ToPercent(int $varID, float $value): int
    {
        $var     = IPS_GetVariable($varID);
        $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];
        if ($profile !== '' && IPS_VariableProfileExists($profile)) {
            $p = IPS_GetVariableProfile($profile);
            if ($p['MaxValue'] > $p['MinValue']) {
                $value = ($value - $p['MinValue']) / ($p['MaxValue'] - $p['MinValue']) * 100;
            }
        }
        return (int)round(max(0, min(100, $value)));
    }

    /**
     * Wert-Aktionen aus einem Ablaufplan einsammeln (rekursiv durch Bedingungen).
     * Liefert { varID: { count, value, actionID } } — nur existierende Variablen.
     */
    private function CollectPlanTargets(int $planID): array
    {
        if ($planID === 0 || !IPS_ScriptExists($planID)) {
            return [];
        }
        $plan = json_decode(IPS_GetScriptContent($planID), true);
        if (!is_array($plan) || !isset($plan['actions'])) {
            return [];
        }
        $out = [];
        $this->WalkActions($plan['actions'], function (array $a) use (&$out) {
            $info = $this->ValueActionInfo($a);
            if ($info === null || !IPS_VariableExists($info['target'])) {
                return;
            }
            $t = $info['target'];
            if (!isset($out[$t])) {
                $out[$t] = ['count' => 0, 'value' => $info['value'], 'actionID' => $a['actionID']];
            }
            $out[$t]['count']++;
        });
        return $out;
    }

    /** Rekursiv über alle Aktionen laufen (inkl. verschachtelter Bedingungs-Zweige). */
    private function WalkActions(array $actions, callable $cb): void
    {
        foreach ($actions as $a) {
            $cb($a);
            $p = $a['parameters'] ?? [];
            foreach (['ACTIONS', 'TRUE_ACTIONS', 'FALSE_ACTIONS', 'ELSE_ACTIONS'] as $k) {
                if (isset($p[$k]) && is_array($p[$k])) {
                    $this->WalkActions($p[$k], $cb);
                }
            }
        }
    }

    /** Wenn die Aktion eine reine Wert-Zuweisung ist: Ziel-Variable + Wert, sonst null. */
    private function ValueActionInfo(array $a): ?array
    {
        $p = $a['parameters'] ?? [];
        if (in_array($a['actionID'], self::VALUE_ACTIONS, true) && isset($p['TARGET'], $p['VALUE'])) {
            return ['target' => (int)$p['TARGET'], 'value' => $p['VALUE']];
        }
        if ($a['actionID'] === self::ACTION_DIM && isset($p['TARGET'], $p['PERCENT_VALUE'])) {
            return ['target' => (int)$p['TARGET'], 'value' => $p['PERCENT_VALUE']];
        }
        return null;
    }

    /**
     * Kundenwerte in den Ablaufplan zurückschreiben; abgewählte Ziele aus dem Plan
     * nehmen (Aktion wird im Attribut geparkt), wieder aktivierte zurücklegen.
     */
    private function SaveToPlan(string $scene, array $values, array $disabled): string
    {
        $planID = $this->GetPlanID($scene);
        if ($planID === 0) {
            return 'Szene hat keinen Ablaufplan';
        }
        $plan = json_decode(IPS_GetScriptContent($planID), true);
        if (!is_array($plan) || !isset($plan['actions'])) {
            return 'Ablaufplan nicht lesbar';
        }

        $targets  = $this->CollectPlanTargets($planID);
        $stashAll = json_decode($this->ReadAttributeString('DisabledActions'), true);
        $stash    = $stashAll[$scene] ?? [];
        $disabled = array_flip($disabled);

        // 1) Werte setzen / abgewählte Aktionen entfernen (nur eindeutige Ziele anfassen)
        $plan['actions'] = $this->RewriteActions($plan['actions'], $targets, $values, $disabled, $stash);

        // 2) Wieder aktivierte Ziele aus dem Parkplatz zurücklegen
        foreach ($stash as $varID => $action) {
            if (!isset($disabled[(int)$varID])) {
                if (isset($values[$varID])) { // neuen Wert direkt übernehmen
                    $action = $this->WithValue($action, $this->CastForVariable((int)$varID, $values[$varID]));
                }
                $plan['actions'][] = $action;
                unset($stash[$varID]);
            }
        }

        $stashAll[$scene] = $stash;
        $this->WriteAttributeString('DisabledActions', json_encode($stashAll));
        IPS_SetScriptContent($planID, json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return '';
    }

    /** Aktionsbaum kopieren: Werte eindeutiger Ziele ersetzen, abgewählte entfernen (in $stash parken). */
    private function RewriteActions(array $actions, array $targets, array $values, array $disabled, array &$stash): array
    {
        $out = [];
        foreach ($actions as $a) {
            $info = $this->ValueActionInfo($a);
            $unique = $info !== null && isset($targets[$info['target']]) && $targets[$info['target']]['count'] === 1;

            if ($unique && isset($disabled[$info['target']])) {
                $stash[(string)$info['target']] = $a; // aus der Szene nehmen, aber aufheben
                continue;
            }
            if ($unique && array_key_exists((string)$info['target'], $values)) {
                $a = $this->WithValue($a, $this->CastForVariable($info['target'], $values[(string)$info['target']]));
            }
            $p = $a['parameters'] ?? [];
            foreach (['ACTIONS', 'TRUE_ACTIONS', 'FALSE_ACTIONS', 'ELSE_ACTIONS'] as $k) {
                if (isset($p[$k]) && is_array($p[$k])) {
                    $a['parameters'][$k] = $this->RewriteActions($p[$k], $targets, $values, $disabled, $stash);
                }
            }
            $out[] = $a;
        }
        return $out;
    }

    /** Neuen Wert in eine Wert-Aktion einsetzen (VALUE bzw. PERCENT_VALUE). */
    private function WithValue(array $action, $value): array
    {
        if ($action['actionID'] === self::ACTION_DIM) {
            $action['parameters']['PERCENT_VALUE'] = max(0, min(100, (int)$value));
        } else {
            $action['parameters']['VALUE'] = $value;
        }
        return $action;
    }

    /** Wert typrichtig zur Zielvariable casten. */
    private function CastForVariable(int $varID, $value)
    {
        if (!IPS_VariableExists($varID)) {
            return $value;
        }
        switch (IPS_GetVariable($varID)['VariableType']) {
            case VARIABLETYPE_BOOLEAN: return (bool)$value;
            case VARIABLETYPE_INTEGER: return (int)$value;
            case VARIABLETYPE_FLOAT:   return (float)$value;
            default:                   return (string)$value;
        }
    }

    /** Wert typrichtig per RequestAction rausschicken; nur senden, wenn abweichend. */
    private function ApplyValue(int $varID, $value): bool
    {
        if (!IPS_VariableExists($varID)) {
            $this->SendDebug('ApplyValue', 'Variable ' . $varID . ' existiert nicht', 0);
            return false;
        }
        $value = $this->CastForVariable($varID, $value);
        if (GetValue($varID) === $value) {
            return true; // SetValueIfChanged-Prinzip: keinen Bus-Traffic ohne Änderung
        }
        return @RequestAction($varID, $value) !== false;
    }

    /** Config fürs Frontend: Szenen mit Zielen aus den Ablaufplänen (+ geparkte, abgewählte Ziele). */
    private function BuildConfig(): array
    {
        $stashAll = json_decode($this->ReadAttributeString('DisabledActions'), true);
        $scenes = [];

        foreach (json_decode($this->ReadPropertyString('Plans'), true) as $row) {
            $planID = (int)$row['PlanID'];
            if (!IPS_ScriptExists($planID)) {
                continue;
            }
            $scene = $row['Scene'] !== '' ? $row['Scene'] : IPS_GetName($planID);
            $scenes[$scene] = [];

            foreach ($this->CollectPlanTargets($planID) as $varID => $info) {
                if ($info['count'] !== 1) {
                    continue; // mehrfach gesetzte Variablen = Ablauf-Logik, nicht anfassen
                }
                $scenes[$scene][] = $this->DescribeTarget($varID, $info['value'], $info['actionID'], true);
            }
            // Abgewählte (geparkte) Ziele mit anzeigen, damit der Kunde sie zurückholen kann
            foreach (($stashAll[$scene] ?? []) as $varID => $action) {
                $info = $this->ValueActionInfo($action);
                if ($info !== null && IPS_VariableExists((int)$varID)) {
                    $scenes[$scene][] = $this->DescribeTarget((int)$varID, $info['value'], $action['actionID'], false);
                }
            }
        }

        // Titel = Name der obersten Ordnerebene über der Instanz (Fallback: Instanzname)
        $topID = $this->InstanceID;
        while (($parentID = IPS_GetParent($topID)) > 0) {
            $topID = $parentID;
        }
        $title = $topID !== $this->InstanceID ? IPS_GetName($topID) : IPS_GetName($this->InstanceID);

        $partitions = json_decode($this->ReadPropertyString('Partitions'), true);

        return [
            'title'      => $title,
            'scenes'     => $scenes,
            'partitions' => is_array($partitions) ? $partitions : null,
            'catalog'    => $this->CatalogForClient(),
            'schedules'  => $this->GetScheduleList(),
            'hint'       => $this->ReadPropertyString('ContactHint')
        ];
    }

    /** Ein Ziel fürs Frontend beschreiben (Label, Typ, Profilgrenzen). */
    private function DescribeTarget(int $varID, $value, string $actionID, bool $enabled): array
    {
        $var     = IPS_GetVariable($varID);
        $profile = $var['VariableCustomProfile'] !== '' ? $var['VariableCustomProfile'] : $var['VariableProfile'];

        // Label: Name aus der Freigabeliste (= Visu-Name), sonst Objekt-Info, sonst Variablenname,
        // bei generischem "Value" der des Geräts
        $cat   = $this->CatalogMap();
        $label = isset($cat[$varID]) ? $cat[$varID]['label'] : trim(IPS_GetObject($varID)['ObjectInfo']);
        if ($label === '') {
            $label = IPS_GetName($varID);
            if (strcasecmp($label, 'Value') === 0) {
                $label = IPS_GetName(IPS_GetParent($varID));
            }
        }

        $target = [
            'variableId' => $varID,
            'label'      => $label,
            'varType'    => $var['VariableType'],
            'value'      => $value,
            'enabled'    => $enabled,
            'type'       => 'auto',
            // vom Kunden ganz entfernbar: nur Geräte aus der Freigabeliste (Hauptvariable)
            'removable'  => isset($cat[$varID]) && $cat[$varID]['role'] === 'main'
        ];
        if ($actionID === self::ACTION_DIM) {
            $target['type'] = 'dim';
            $target += ['min' => 0, 'max' => 100, 'step' => 1, 'suffix' => '%'];
        }
        if (stripos($profile, 'HexColor') !== false) {
            $target['type'] = 'color';
        }

        if ($target['type'] === 'auto' && $profile !== '' && IPS_VariableProfileExists($profile)) {
            $p = IPS_GetVariableProfile($profile);
            $target['min']    = $p['MinValue'];
            $target['max']    = $p['MaxValue'];
            $target['step']   = $p['StepSize'];
            $target['suffix'] = trim($p['Suffix']);
            if (count($p['Associations']) > 0) {
                $target['options'] = array_map(
                    fn($a) => ['value' => $a['Value'], 'name' => $a['Name']],
                    $p['Associations']
                );
            }
        }
        return $target;
    }

    private function RegisterHook(string $WebHook): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::WEBHOOK_CONTROL_GUID);
        if (count($ids) === 0) {
            return;
        }
        $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true);
        $found = false;
        foreach ($hooks as $i => $hook) {
            if ($hook['Hook'] === $WebHook) {
                if ($hook['TargetID'] === $this->InstanceID) {
                    return; // schon korrekt registriert
                }
                $hooks[$i]['TargetID'] = $this->InstanceID;
                $found = true;
            }
            // Alten Hook dieser Instanz entfernen (z. B. nach Umbenennung)
            if ($hook['TargetID'] === $this->InstanceID && $hook['Hook'] !== $WebHook) {
                unset($hooks[$i]);
            }
        }
        if (!$found) {
            $hooks[] = ['Hook' => $WebHook, 'TargetID' => $this->InstanceID];
        }
        IPS_SetProperty($ids[0], 'Hooks', json_encode(array_values($hooks)));
        IPS_ApplyChanges($ids[0]);
    }

    private function UnregisterHookByTarget(): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::WEBHOOK_CONTROL_GUID);
        if (count($ids) === 0) {
            return;
        }
        $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true);
        $new = array_values(array_filter($hooks, fn($h) => $h['TargetID'] !== $this->InstanceID));
        if (count($new) !== count($hooks)) {
            IPS_SetProperty($ids[0], 'Hooks', json_encode($new));
            IPS_ApplyChanges($ids[0]);
        }
    }
}
