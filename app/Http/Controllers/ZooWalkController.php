<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 去动物园散步才是正经事 · 微信云托管数据同步 API
 *
 * 用户身份：优先取云托管网关注入的 X-WX-OPENID（微信保证可信、免登录）；
 *           公网域名调用时回退 X-Client-Id，保持兼容。
 * 管理员：  口令只在服务端校验，通过后下发 HMAC 短期令牌；写目录时校验令牌。
 *           当前为全局只读模式：ADMIN_EDIT_ENABLED=false 时禁止一切管理员登录与目录写入。
 * 数据库：  使用云托管 MySQL，连接参数来自环境变量
 *           MYSQL_ADDRESS / MYSQL_USERNAME / MYSQL_PASSWORD / MYSQL_DATABASE。
 */
class ZooWalkController extends Controller
{
    const MAX_PAYLOAD = 6 * 1024 * 1024; // 6 MB
    const DEFAULT_SCOPE = 'default';
    const TOKEN_TTL = 2592000; // 30 天（秒）

    // ===== 全局只读开关（与前端 utils/admin.js 保持一致）=====
    // false：禁止管理员登录、禁止写目录，任何令牌/口令都无法解锁编辑功能。
    // true ：恢复原管理员机制。改这一处即可，无需改动其他接口。
    const ADMIN_EDIT_ENABLED = false;

    // ============ 8 个接口 ============

    /** GET /api/health */
    public function health()
    {
        \App\Services\ZooWalkInitializer::ensure();
        try {
            DB::select('SELECT 1 AS ok');
        } catch (\Throwable $e) {
            return $this->fail(500, 'DB_ERROR', '数据库不可用：' . $e->getMessage());
        }
        return $this->ok(['status' => 'ok', 'time' => $this->now()]);
    }

    /** POST /api/admin/login */
    public function adminLogin(Request $request)
    {
        // 全局只读模式：直接拒绝登录，任何口令都无法换取管理员令牌。
        if (!self::ADMIN_EDIT_ENABLED) {
            return $this->fail(403, 'EDIT_DISABLED', '当前为只读模式，编辑功能已关闭');
        }
        // 优先读云托管环境变量；未配置时使用内置兜底值，保证管理员功能开箱可用。
        $key = (string) env('ZOOWALK_ADMIN_KEY', 'zdvgzxvfHJSFDGSDcbbcawerf');
        $password = (string) env('ZOOWALK_ADMIN_PASSWORD', 'rsktorp6841');
        if ($key === '' || $password === '') {
            return $this->fail(503, 'ADMIN_NOT_CONFIGURED', '服务端未配置管理员凭据');
        }
        if ((string) $request->input('password', '') !== $password) {
            return $this->fail(401, 'INVALID_PASSWORD', '管理口令不正确');
        }
        return $this->ok([
            'token'    => $this->signAdminToken($key),
            'expireAt' => $this->now() + self::TOKEN_TTL * 1000,
        ]);
    }

    /** GET /api/bootstrap —— 一次性拉取全部快照 */
    public function bootstrap(Request $request)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $scope = substr((string) $request->query('scope', self::DEFAULT_SCOPE), 0, 64);

        $catalogRows = DB::select(
            'SELECT payload, updated_at FROM zoowalk_catalog WHERE scope_key = ? LIMIT 1',
            [$scope]
        );
        $draftRows = DB::select(
            'SELECT payload FROM zoowalk_draft WHERE client_id = ? LIMIT 1',
            [$clientId]
        );
        $planRows = DB::select(
            'SELECT payload FROM zoowalk_plans WHERE client_id = ? ORDER BY created_at DESC',
            [$clientId]
        );
        $ratingRows = DB::select(
            'SELECT item_id, plan_id, score, created_at, updated_at FROM zoowalk_ratings WHERE client_id = ?',
            [$clientId]
        );
        $placeRows = DB::select(
            'SELECT payload FROM zoowalk_places WHERE client_id = ? ORDER BY created_at DESC',
            [$clientId]
        );
        $routineRows = DB::select(
            'SELECT payload FROM zoowalk_routines WHERE client_id = ? ORDER BY updated_at DESC',
            [$clientId]
        );

        $catalog = null;
        if (count($catalogRows) > 0) {
            $catalog = $this->parseJson($catalogRows[0]->payload);
        }

        $ratings = [];
        foreach ($ratingRows as $row) {
            $ratings[] = [
                'itemId'    => $row->item_id,
                'planId'    => $row->plan_id,
                'score'     => (int) $row->score,
                'createdAt' => (int) $row->created_at,
                'updatedAt' => (int) $row->updated_at,
            ];
        }

        return $this->ok([
            'clientId'         => $clientId,
            'catalog'          => $catalog,
            'catalogUpdatedAt' => count($catalogRows) > 0 ? (int) $catalogRows[0]->updated_at : 0,
            'draft'            => count($draftRows) > 0 ? ($this->parseJson($draftRows[0]->payload) ?: []) : [],
            'plans'            => $this->parseList($planRows),
            'ratings'          => $ratings,
            'places'           => $this->parseList($placeRows),
            'routines'         => $this->parseList($routineRows),
            'serverTime'       => $this->now(),
        ]);
    }

    /** PUT /api/catalog —— 需管理员令牌 */
    public function putCatalog(Request $request)
    {
        $guard = $this->requireAdmin($request);
        if ($guard !== null) {
            return $guard;
        }
        $payload = $this->payloadOf($request->input('catalog'));
        if ($payload === null) {
            return $this->fail(400, 'INVALID_PAYLOAD', '目录内容无效或过大');
        }
        $scope = substr((string) $request->input('scope', self::DEFAULT_SCOPE), 0, 64);
        $now = $this->now();
        DB::statement(
            'INSERT INTO zoowalk_catalog (scope_key, payload, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = VALUES(updated_at)',
            [$scope, $payload, $now]
        );
        return $this->ok(['updatedAt' => $now]);
    }

    /** PUT /api/draft */
    public function putDraft(Request $request)
    {
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $payload = $this->payloadOf($request->input('items'));
        if ($payload === null) {
            return $this->fail(400, 'INVALID_PAYLOAD', '草稿内容无效或过大');
        }
        $now = $this->now();
        DB::statement(
            'INSERT INTO zoowalk_draft (client_id, payload, updated_at) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE payload = VALUES(payload), updated_at = VALUES(updated_at)',
            [$clientId, $payload, $now]
        );
        return $this->ok(['updatedAt' => $now]);
    }

    /** PUT /api/plans —— 整体覆盖（事务） */
    public function putPlans(Request $request)
    {
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $raw = $request->input('plans');
        if (!is_array($raw) || strlen(json_encode($raw)) > self::MAX_PAYLOAD) {
            return $this->fail(400, 'INVALID_PAYLOAD', '日程内容无效或过大');
        }
        $now = $this->now();
        DB::transaction(function () use ($clientId, $raw, $now) {
            DB::delete('DELETE FROM zoowalk_plans WHERE client_id = ?', [$clientId]);
            foreach ($raw as $plan) {
                if (!is_array($plan)) {
                    continue;
                }
                $payload = $this->payloadOf($plan);
                if ($payload === null) {
                    throw new \InvalidArgumentException('日程内容无效');
                }
                DB::insert(
                    'INSERT INTO zoowalk_plans
                     (id, client_id, plan_no, title, plan_date, status, payload, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        substr((string) (isset($plan['id']) ? $plan['id'] : ''), 0, 96),
                        $clientId,
                        substr((string) (isset($plan['planNo']) ? $plan['planNo'] : ''), 0, 32),
                        substr((string) (isset($plan['title']) ? $plan['title'] : ''), 0, 128),
                        substr((string) (isset($plan['date']) ? $plan['date'] : ''), 0, 16),
                        substr((string) (isset($plan['status']) ? $plan['status'] : 'pending'), 0, 16),
                        $payload,
                        (int) (isset($plan['createdAt']) ? $plan['createdAt'] : $now),
                        (int) (isset($plan['updatedAt']) ? $plan['updatedAt'] : $now),
                    ]
                );
            }
        });
        return $this->ok(['count' => count($raw), 'updatedAt' => $now]);
    }

    /** PUT /api/ratings —— 整体覆盖（事务） */
    public function putRatings(Request $request)
    {
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $raw = $request->input('ratings');
        if (!is_array($raw) || count($raw) > 5000) {
            return $this->fail(400, 'INVALID_PAYLOAD', '评分内容无效或过多');
        }
        $now = $this->now();
        DB::transaction(function () use ($clientId, $raw, $now) {
            DB::delete('DELETE FROM zoowalk_ratings WHERE client_id = ?', [$clientId]);
            foreach ($raw as $record) {
                if (!is_array($record)) {
                    continue;
                }
                $score = (int) (isset($record['score']) ? $record['score'] : 0);
                if ($score < 1 || $score > 5) {
                    continue;
                }
                DB::insert(
                    'INSERT INTO zoowalk_ratings (client_id, item_id, plan_id, score, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [
                        $clientId,
                        substr((string) (isset($record['itemId']) ? $record['itemId'] : ''), 0, 96),
                        substr((string) (isset($record['planId']) ? $record['planId'] : ''), 0, 96),
                        $score,
                        (int) (isset($record['createdAt']) ? $record['createdAt'] : $now),
                        (int) (isset($record['updatedAt']) ? $record['updatedAt'] : $now),
                    ]
                );
            }
        });
        return $this->ok(['count' => count($raw), 'updatedAt' => $now]);
    }

    /** PUT /api/places —— 整体覆盖（事务） */
    public function putPlaces(Request $request)
    {
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $raw = $request->input('places');
        if (!is_array($raw) || strlen(json_encode($raw)) > self::MAX_PAYLOAD) {
            return $this->fail(400, 'INVALID_PAYLOAD', '打卡地内容无效或过大');
        }
        $now = $this->now();
        DB::transaction(function () use ($clientId, $raw, $now) {
            DB::delete('DELETE FROM zoowalk_places WHERE client_id = ?', [$clientId]);
            foreach ($raw as $place) {
                if (!is_array($place)) {
                    continue;
                }
                $payload = $this->payloadOf($place);
                if ($payload === null) {
                    throw new \InvalidArgumentException('打卡地内容无效');
                }
                DB::insert(
                    'INSERT INTO zoowalk_places (id, client_id, name, payload, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [
                        substr((string) (isset($place['id']) ? $place['id'] : ''), 0, 96),
                        $clientId,
                        substr((string) (isset($place['name']) ? $place['name'] : ''), 0, 128),
                        $payload,
                        (int) (isset($place['createdAt']) ? $place['createdAt'] : $now),
                        $now,
                    ]
                );
            }
        });
        return $this->ok(['count' => count($raw), 'updatedAt' => $now]);
    }

    /** PUT /api/routines —— 常驻计划整体覆盖（事务） */
    public function putRoutines(Request $request)
    {
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $raw = $request->input('routines');
        if (!is_array($raw) || strlen(json_encode($raw)) > self::MAX_PAYLOAD) {
            return $this->fail(400, 'INVALID_PAYLOAD', '常驻计划内容无效或过大');
        }
        $now = $this->now();
        DB::transaction(function () use ($clientId, $raw, $now) {
            DB::delete('DELETE FROM zoowalk_routines WHERE client_id = ?', [$clientId]);
            foreach ($raw as $routine) {
                if (!is_array($routine)) {
                    continue;
                }
                $payload = $this->payloadOf($routine);
                if ($payload === null) {
                    throw new \InvalidArgumentException('常驻计划内容无效');
                }
                DB::insert(
                    'INSERT INTO zoowalk_routines (id, client_id, type, title, payload, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [
                        substr((string) (isset($routine['id']) ? $routine['id'] : ''), 0, 96),
                        $clientId,
                        substr((string) (isset($routine['type']) ? $routine['type'] : 'class'), 0, 16),
                        substr((string) (isset($routine['title']) ? $routine['title'] : ''), 0, 128),
                        $payload,
                        (int) (isset($routine['createdAt']) ? $routine['createdAt'] : $now),
                        $now,
                    ]
                );
            }
        });
        return $this->ok(['count' => count($raw), 'updatedAt' => $now]);
    }

    /** GET /api/debug/headers —— 联调辅助：回显网关注入的微信头（上线后可删） */
    public function debugHeaders(Request $request)
    {
        return $this->ok([
            'X-WX-OPENID'        => $request->header('X-WX-OPENID', ''),
            'X-WX-APPID'         => $request->header('X-WX-APPID', ''),
            'X-WX-ENV'           => $request->header('X-WX-ENV', ''),
            'X-WX-SOURCE'        => $request->header('X-WX-SOURCE', ''),
            'X-WX-UNIONID'       => $request->header('X-WX-UNIONID', ''),
            'X-WX-FROM-OPENID'   => $request->header('X-WX-FROM-OPENID', ''),
            'X-Client-Id'        => $request->header('X-Client-Id', ''),
            'resolvedClientId'   => $this->clientIdOf($request),
            'env'                => [
                'CBR_ENV_ID'    => getenv('CBR_ENV_ID') ?: '',
                'MYSQL_DATABASE' => getenv('MYSQL_DATABASE') ?: '',
            ],
        ]);
    }

    // ============ 辅助方法 ============

    /**
     * 用户标识：云托管 X-WX-OPENID 优先，公网调用回退 X-Client-Id。
     * 规范化为 [A-Za-z0-9_-]{4,64}，避免非法字符导致 SQL 问题。
     */
    private function clientIdOf(Request $request)
    {
        $openid = (string) $request->header('X-WX-OPENID', '');
        $from = (string) $request->header('X-WX-FROM-OPENID', '');
        $value = $openid !== '' ? $openid : $from;
        if ($value === '') {
            $value = (string) $request->header('X-Client-Id', '');
            if ($value === '') {
                $value = (string) $request->input('clientId', '');
            }
        }
        $value = preg_replace('/[^A-Za-z0-9_-]/', '_', trim($value));
        $value = substr($value, 0, 64);
        return strlen($value) >= 4 ? $value : null;
    }

    private function requireAdmin(Request $request)
    {
        // 全局只读模式：所有写目录操作统一拒绝，令牌/口令均无法绕过。
        if (!self::ADMIN_EDIT_ENABLED) {
            return $this->fail(403, 'EDIT_DISABLED', '当前为只读模式，目录不可修改');
        }
        $key = (string) env('ZOOWALK_ADMIN_KEY', 'zdvgzxvfHJSFDGSDcbbcawerf');
        if ($key === '') {
            return $this->fail(503, 'ADMIN_NOT_CONFIGURED', '服务端未配置 ZOOWALK_ADMIN_KEY');
        }
        $headerKey = (string) $request->header('X-Admin-Key', '');
        $token = (string) $request->header('X-Admin-Token', '');
        if ($headerKey !== $key && !$this->verifyAdminToken($token, $key)) {
            return $this->fail(403, 'FORBIDDEN', '管理员身份已失效，请重新登录');
        }
        return null;
    }

    private function signAdminToken($key)
    {
        $payload = $this->base64UrlEncode(json_encode(['exp' => $this->now() + self::TOKEN_TTL * 1000]));
        $sig = $this->base64UrlEncode(hash_hmac('sha256', $payload, $key, true));
        return $payload . '.' . $sig;
    }

    private function verifyAdminToken($token, $key)
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return false;
        }
        $expected = $this->base64UrlEncode(hash_hmac('sha256', $parts[0], $key, true));
        if (!hash_equals($expected, $parts[1])) {
            return false;
        }
        $payload = json_decode($this->base64UrlDecode($parts[0]), true);
        return is_array($payload) && (int) (isset($payload['exp']) ? $payload['exp'] : 0) > $this->now();
    }

    private function base64UrlEncode($data)
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode($data)
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/')) ?: '';
    }

    private function payloadOf($value)
    {
        if (is_array($value)) {
            $value = json_encode($value);
        }
        if (!is_string($value) || strlen($value) > self::MAX_PAYLOAD) {
            return null;
        }
        return $this->parseJson($value) === null ? null : $value;
    }

    private function parseJson($value)
    {
        if (!is_string($value)) {
            return null;
        }
        return json_decode($value, true);
    }

    private function parseList($rows)
    {
        $result = [];
        foreach ($rows as $row) {
            $item = $this->parseJson($row->payload);
            if ($item !== null) {
                $result[] = $item;
            }
        }
        return $result;
    }

    private function ok($data)
    {
        return response()->json(['ok' => true, 'data' => $data, 'error' => null]);
    }

    private function fail($status, $code, $message)
    {
        return response()->json(
            ['ok' => false, 'data' => null, 'error' => ['code' => $code, 'message' => $message]],
            $status
        );
    }

    private function now()
    {
        return (int) (microtime(true) * 1000);
    }
}
