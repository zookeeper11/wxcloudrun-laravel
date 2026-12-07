<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 去动物园散步才是正经事 · 账号 / 传音筒分组 / 日程推送响应 API
 *
 * 身份：沿用 ZooWalkController 的规则 —— 云托管 X-WX-OPENID 优先，公网回退 X-Client-Id。
 * 状态：unviewed（未查看）/ viewed（已查看）/ known（已知晓）/ todo（待办中）/ rejected（驳回，必填原因）。
 */
class SocialController extends Controller
{
    const MAX_PAYLOAD = 6 * 1024 * 1024;
    const VALID_STATUS = ['unviewed', 'viewed', 'known', 'todo', 'rejected'];

    // ==================== 账号 ====================

    /** POST /api/user/register —— 注册昵称，返回邀请码 */
    public function register(Request $request)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $nickname = trim((string) $request->input('nickname', ''));
        if ($nickname === '' || mb_strlen($nickname) > 32) {
            return $this->fail(400, 'INVALID_NICKNAME', '昵称需为 1-32 个字符');
        }
        $now = $this->now();
        $existing = DB::select('SELECT client_id, nickname, invite_code FROM zoowalk_users WHERE client_id = ? LIMIT 1', [$clientId]);
        if (count($existing) > 0) {
            // 已注册：允许更新昵称，邀请码不变
            DB::update('UPDATE zoowalk_users SET nickname = ?, updated_at = ? WHERE client_id = ?', [$nickname, $now, $clientId]);
            return $this->ok([
                'clientId' => $clientId,
                'nickname' => $nickname,
                'inviteCode' => $existing[0]->invite_code,
                'updated' => true,
            ]);
        }
        $inviteCode = $this->genInviteCode();
        DB::insert(
            'INSERT INTO zoowalk_users (client_id, nickname, invite_code, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
            [$clientId, $nickname, $inviteCode, $now, $now]
        );
        return $this->ok([
            'clientId' => $clientId,
            'nickname' => $nickname,
            'inviteCode' => $inviteCode,
            'updated' => false,
        ]);
    }

    /** GET /api/user/profile —— 当前用户资料 */
    public function profile(Request $request)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $rows = DB::select('SELECT client_id, nickname, invite_code, created_at FROM zoowalk_users WHERE client_id = ? LIMIT 1', [$clientId]);
        if (count($rows) === 0) {
            return $this->ok(['registered' => false, 'clientId' => $clientId]);
        }
        return $this->ok([
            'registered' => true,
            'clientId' => $clientId,
            'nickname' => $rows[0]->nickname,
            'inviteCode' => $rows[0]->invite_code,
            'createdAt' => (int) $rows[0]->created_at,
        ]);
    }

    /** GET /api/user/search?keyword=xxx —— 按昵称或邀请码搜索用户 */
    public function searchUser(Request $request)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $keyword = trim((string) $request->query('keyword', ''));
        if ($keyword === '') {
            return $this->ok(['users' => []]);
        }
        $like = '%' . $keyword . '%';
        $rows = DB::select(
            'SELECT client_id, nickname, invite_code FROM zoowalk_users
             WHERE nickname LIKE ? OR invite_code = ? ORDER BY updated_at DESC LIMIT 20',
            [$like, $keyword]
        );
        $users = [];
        foreach ($rows as $row) {
            $users[] = [
                'clientId' => $row->client_id,
                'nickname' => $row->nickname,
                'inviteCode' => $row->invite_code,
            ];
        }
        return $this->ok(['users' => $users]);
    }

    // ==================== 分组 ====================

    /** GET /api/groups —— 我创建或加入的分组 */
    public function listGroups(Request $request)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $rows = DB::select(
            'SELECT g.id, g.name, g.owner_id, g.created_at,
                    (SELECT COUNT(*) FROM zoowalk_group_members m WHERE m.group_id = g.id) AS member_count
             FROM zoowalk_groups g
             WHERE g.owner_id = ? OR EXISTS (
                 SELECT 1 FROM zoowalk_group_members m2 WHERE m2.group_id = g.id AND m2.client_id = ?
             )
             ORDER BY g.created_at DESC',
            [$clientId, $clientId]
        );
        $groups = [];
        foreach ($rows as $row) {
            $groups[] = [
                'id' => $row->id,
                'name' => $row->name,
                'ownerId' => $row->owner_id,
                'isOwner' => $row->owner_id === $clientId,
                'memberCount' => (int) $row->member_count,
                'createdAt' => (int) $row->created_at,
            ];
        }
        return $this->ok(['groups' => $groups]);
    }

    /** POST /api/groups —— 创建分组（创建者自动成为成员） */
    public function createGroup(Request $request)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $name = trim((string) $request->input('name', ''));
        if ($name === '' || mb_strlen($name) > 32) {
            return $this->fail(400, 'INVALID_NAME', '分组名称需为 1-32 个字符');
        }
        $nickname = $this->nicknameOf($clientId);
        $id = $this->genId('g');
        $now = $this->now();
        DB::transaction(function () use ($id, $clientId, $name, $nickname, $now) {
            DB::insert(
                'INSERT INTO zoowalk_groups (id, owner_id, name, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
                [$id, $clientId, $name, $now, $now]
            );
            DB::insert(
                'INSERT INTO zoowalk_group_members (group_id, client_id, nickname, joined_at) VALUES (?, ?, ?, ?)',
                [$id, $clientId, $nickname, $now]
            );
        });
        return $this->ok(['id' => $id, 'name' => $name, 'ownerId' => $clientId, 'memberCount' => 1]);
    }

    /** GET /api/groups/{id}/members —— 分组成员列表 */
    public function listMembers(Request $request, $id)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        if (!$this->isMember($id, $clientId)) {
            return $this->fail(403, 'FORBIDDEN', '你不是该分组成员');
        }
        $group = DB::select('SELECT owner_id, name FROM zoowalk_groups WHERE id = ? LIMIT 1', [$id]);
        if (count($group) === 0) {
            return $this->fail(404, 'NOT_FOUND', '分组不存在');
        }
        $rows = DB::select(
            'SELECT client_id, nickname, joined_at FROM zoowalk_group_members WHERE group_id = ? ORDER BY joined_at ASC',
            [$id]
        );
        $members = [];
        foreach ($rows as $row) {
            $members[] = [
                'clientId' => $row->client_id,
                'nickname' => $row->nickname,
                'isOwner' => $row->client_id === $group[0]->owner_id,
                'isMe' => $row->client_id === $clientId,
                'joinedAt' => (int) $row->joined_at,
            ];
        }
        return $this->ok(['id' => $id, 'name' => $group[0]->name, 'members' => $members]);
    }

    /** POST /api/groups/{id}/members —— 按邀请码/昵称添加成员（仅组长） */
    public function addMember(Request $request, $id)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $group = DB::select('SELECT owner_id FROM zoowalk_groups WHERE id = ? LIMIT 1', [$id]);
        if (count($group) === 0) {
            return $this->fail(404, 'NOT_FOUND', '分组不存在');
        }
        if ($group[0]->owner_id !== $clientId) {
            return $this->fail(403, 'FORBIDDEN', '仅组长可以添加成员');
        }
        $keyword = trim((string) $request->input('inviteCode', ''));
        if ($keyword === '') {
            return $this->fail(400, 'INVALID_PAYLOAD', '请填写邀请码');
        }
        $target = DB::select(
            'SELECT client_id, nickname FROM zoowalk_users WHERE invite_code = ? OR client_id = ? LIMIT 1',
            [$keyword, $keyword]
        );
        if (count($target) === 0) {
            return $this->fail(404, 'USER_NOT_FOUND', '未找到该邀请码对应的用户');
        }
        $targetId = $target[0]->client_id;
        if ($targetId === $clientId) {
            return $this->fail(400, 'ALREADY_MEMBER', '你已在分组中');
        }
        $dup = DB::select('SELECT 1 FROM zoowalk_group_members WHERE group_id = ? AND client_id = ? LIMIT 1', [$id, $targetId]);
        if (count($dup) > 0) {
            return $this->fail(400, 'ALREADY_MEMBER', '该用户已在分组中');
        }
        DB::insert(
            'INSERT INTO zoowalk_group_members (group_id, client_id, nickname, joined_at) VALUES (?, ?, ?, ?)',
            [$id, $targetId, $target[0]->nickname, $this->now()]
        );
        return $this->ok(['clientId' => $targetId, 'nickname' => $target[0]->nickname]);
    }

    /** DELETE /api/groups/{id}/members/{memberId} —— 移除成员（仅组长） */
    public function removeMember(Request $request, $id, $memberId)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $group = DB::select('SELECT owner_id FROM zoowalk_groups WHERE id = ? LIMIT 1', [$id]);
        if (count($group) === 0) {
            return $this->fail(404, 'NOT_FOUND', '分组不存在');
        }
        if ($group[0]->owner_id !== $clientId) {
            return $this->fail(403, 'FORBIDDEN', '仅组长可以移除成员');
        }
        if ($memberId === $clientId) {
            return $this->fail(400, 'FORBIDDEN', '不能移除组长');
        }
        DB::delete('DELETE FROM zoowalk_group_members WHERE group_id = ? AND client_id = ?', [$id, $memberId]);
        return $this->ok(['removed' => true]);
    }

    // ==================== 日程推送 ====================

    /** POST /api/pushes —— 发布日程到分组（同时为所有成员建响应记录） */
    public function createPush(Request $request)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $groupId = trim((string) $request->input('groupId', ''));
        $plan = $request->input('plan');
        if ($groupId === '' || !is_array($plan)) {
            return $this->fail(400, 'INVALID_PAYLOAD', '分组或日程内容无效');
        }
        if (!$this->isMember($groupId, $clientId)) {
            return $this->fail(403, 'FORBIDDEN', '你不是该分组成员');
        }
        $planJson = json_encode($plan);
        if (!is_string($planJson) || strlen($planJson) > self::MAX_PAYLOAD) {
            return $this->fail(400, 'INVALID_PAYLOAD', '日程内容过大');
        }
        $id = $this->genId('p');
        $now = $this->now();
        $nickname = $this->nicknameOf($clientId);
        $title = substr((string) (isset($plan['title']) ? $plan['title'] : '日程安排'), 0, 128);
        $date = substr((string) (isset($plan['date']) ? $plan['date'] : ''), 0, 16);

        DB::transaction(function () use ($id, $groupId, $clientId, $nickname, $title, $date, $planJson, $now) {
            DB::insert(
                'INSERT INTO zoowalk_pushes (id, group_id, publisher_id, publisher_name, title, plan_date, payload, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $groupId, $clientId, $nickname, $title, $date, $planJson, $now]
            );
            $members = DB::select('SELECT client_id, nickname FROM zoowalk_group_members WHERE group_id = ?', [$groupId]);
            foreach ($members as $member) {
                // 发布者自己默认已知晓，其他成员为未查看
                $status = $member->client_id === $clientId ? 'known' : 'unviewed';
                DB::insert(
                    'INSERT INTO zoowalk_responses (push_id, client_id, nickname, status, reason, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?)',
                    [$id, $member->client_id, $member->nickname, $status, '', $now]
                );
            }
        });
        return $this->ok(['id' => $id, 'groupId' => $groupId, 'createdAt' => $now]);
    }

    /** GET /api/pushes —— 我收到的推送（含我的响应状态与发布者昵称） */
    public function listPushes(Request $request)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $rows = DB::select(
            'SELECT p.id, p.group_id, p.publisher_id, p.publisher_name, p.title, p.plan_date, p.created_at,
                    r.status AS my_status, r.reason AS my_reason, r.updated_at AS my_updated_at,
                    g.name AS group_name,
                    (SELECT COUNT(*) FROM zoowalk_responses r2 WHERE r2.push_id = p.id) AS total_count,
                    (SELECT COUNT(*) FROM zoowalk_responses r3 WHERE r3.push_id = p.id AND r3.status = "known") AS known_count,
                    (SELECT COUNT(*) FROM zoowalk_responses r4 WHERE r4.push_id = p.id AND r4.status = "todo") AS todo_count,
                    (SELECT COUNT(*) FROM zoowalk_responses r5 WHERE r5.push_id = p.id AND r5.status = "rejected") AS rejected_count
             FROM zoowalk_pushes p
             INNER JOIN zoowalk_responses r ON r.push_id = p.id AND r.client_id = ?
             LEFT JOIN zoowalk_groups g ON g.id = p.group_id
             ORDER BY p.created_at DESC LIMIT 200',
            [$clientId]
        );
        $pushes = [];
        foreach ($rows as $row) {
            $pushes[] = [
                'id' => $row->id,
                'groupId' => $row->group_id,
                'groupName' => $row->group_name ?: '',
                'publisherId' => $row->publisher_id,
                'publisherName' => $row->publisher_name,
                'title' => $row->title,
                'date' => $row->plan_date,
                'createdAt' => (int) $row->created_at,
                'myStatus' => $row->my_status,
                'myReason' => $row->my_reason,
                'myUpdatedAt' => (int) $row->my_updated_at,
                'isPublisher' => $row->publisher_id === $clientId,
                'summary' => [
                    'total' => (int) $row->total_count,
                    'known' => (int) $row->known_count,
                    'todo' => (int) $row->todo_count,
                    'rejected' => (int) $row->rejected_count,
                ],
            ];
        }
        return $this->ok(['pushes' => $pushes]);
    }

    /** GET /api/pushes/{id} —— 推送详情（日程内容 + 全部成员响应） */
    public function getPush(Request $request, $id)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $rows = DB::select('SELECT * FROM zoowalk_pushes WHERE id = ? LIMIT 1', [$id]);
        if (count($rows) === 0) {
            return $this->fail(404, 'NOT_FOUND', '日程推送不存在');
        }
        $push = $rows[0];
        if (!$this->isMember($push->group_id, $clientId)) {
            return $this->fail(403, 'FORBIDDEN', '你不是该分组成员');
        }
        $responses = DB::select(
            'SELECT client_id, nickname, status, reason, updated_at FROM zoowalk_responses WHERE push_id = ? ORDER BY updated_at DESC',
            [$id]
        );
        $items = [];
        foreach ($responses as $row) {
            $items[] = [
                'clientId' => $row->client_id,
                'nickname' => $row->nickname,
                'status' => $row->status,
                'reason' => $row->reason,
                'updatedAt' => (int) $row->updated_at,
            ];
        }
        $my = null;
        foreach ($items as $item) {
            if ($item['clientId'] === $clientId) {
                $my = $item;
                break;
            }
        }
        return $this->ok([
            'id' => $push->id,
            'groupId' => $push->group_id,
            'publisherId' => $push->publisher_id,
            'publisherName' => $push->publisher_name,
            'title' => $push->title,
            'date' => $push->plan_date,
            'createdAt' => (int) $push->created_at,
            'plan' => $this->parseJson($push->payload),
            'isPublisher' => $push->publisher_id === $clientId,
            'myStatus' => $my ? $my['status'] : 'unviewed',
            'responses' => $items,
        ]);
    }

    /** POST /api/pushes/{id}/response —— 更新我的响应状态（rejected 必须填原因） */
    public function respond(Request $request, $id)
    {
        \App\Services\ZooWalkInitializer::ensure();
        $clientId = $this->clientIdOf($request);
        if ($clientId === null) {
            return $this->fail(400, 'INVALID_CLIENT', '客户端标识无效');
        }
        $status = (string) $request->input('status', '');
        if (!in_array($status, self::VALID_STATUS, true)) {
            return $this->fail(400, 'INVALID_STATUS', '响应状态无效');
        }
        $reason = trim((string) $request->input('reason', ''));
        if ($status === 'rejected' && $reason === '') {
            return $this->fail(400, 'REASON_REQUIRED', '驳回时必须填写原因');
        }
        if (mb_strlen($reason) > 500) {
            return $this->fail(400, 'REASON_TOO_LONG', '原因不能超过 500 字');
        }
        $row = DB::select('SELECT client_id, nickname FROM zoowalk_responses WHERE push_id = ? AND client_id = ? LIMIT 1', [$id, $clientId]);
        if (count($row) === 0) {
            return $this->fail(404, 'NOT_FOUND', '响应记录不存在');
        }
        $now = $this->now();
        // 驳回之外的原因清空，避免残留
        $savedReason = $status === 'rejected' ? $reason : '';
        DB::update(
            'UPDATE zoowalk_responses SET status = ?, reason = ?, updated_at = ? WHERE push_id = ? AND client_id = ?',
            [$status, $savedReason, $now, $id, $clientId]
        );
        return $this->ok([
            'pushId' => $id,
            'clientId' => $clientId,
            'status' => $status,
            'reason' => $savedReason,
            'updatedAt' => $now,
        ]);
    }

    // ==================== 辅助方法 ====================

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

    private function nicknameOf($clientId)
    {
        $rows = DB::select('SELECT nickname FROM zoowalk_users WHERE client_id = ? LIMIT 1', [$clientId]);
        return count($rows) > 0 ? $rows[0]->nickname : ('用户' . substr($clientId, -4));
    }

    private function isMember($groupId, $clientId)
    {
        $rows = DB::select('SELECT 1 FROM zoowalk_group_members WHERE group_id = ? AND client_id = ? LIMIT 1', [$groupId, $clientId]);
        return count($rows) > 0;
    }

    private function genInviteCode()
    {
        for ($i = 0; $i < 20; $i += 1) {
            $code = strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'), 0, 6));
            $dup = DB::select('SELECT 1 FROM zoowalk_users WHERE invite_code = ? LIMIT 1', [$code]);
            if (count($dup) === 0) {
                return $code;
            }
        }
        return strtoupper(substr(md5(uniqid('', true)), 0, 6));
    }

    private function genId($prefix)
    {
        return $prefix . '_' . date('ymdHis') . '_' . substr(md5(uniqid('', true)), 0, 8);
    }

    private function parseJson($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $data = json_decode($value, true);
        return is_array($data) ? $data : null;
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
