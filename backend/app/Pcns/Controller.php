<?php

namespace App\Pcns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * JSON endpoints behind `/pcns/*` (web session auth, see routes/pcns.php).
 * The browser never talks to the hub directly: these endpoints mint the
 * short-lived user token, proxy the inbox as the authenticated identity, and
 * own the rule CRUD with optimistic versioning.
 */
class Controller
{
    private function user(bool $manage = false)
    {
        $u = auth()->user();
        abort_unless(Access::active($u) && (! $manage || Access::allows($u, 'notification.manage')), 403);

        return $u;
    }

    public function context()
    {
        $u = $this->user();

        return [
            'enabled' => config('pcns.enabled') && Schema::hasTable('pcns_outbox'),
            'sandbox' => config('pcns.sandbox'),
            'app' => (string) config('pcns.app'),
            'companies' => Access::companies($u),
            'manage' => config('pcns.enabled')
                && Schema::hasTable('pcns_rules')
                && Access::allows($u, 'notification.manage'),
            'socket' => (bool) (config('pcns.reverb_key') && config('pcns.reverb_url')),
            'events' => Events::meta(),
        ];
    }

    public function socket()
    {
        $u = $this->user();

        return response()->json([
            'user_id' => (int) $u->id,
            'token' => Client::token($u, 'socket', Access::companies($u)->pluck('id')->all()),
            'key_id' => config('pcns.key'),
            'channel' => 'private-user.'.$u->id,
            'url' => config('pcns.reverb_url'),
            'key' => config('pcns.reverb_key'),
        ])->header('Cache-Control', 'no-store');
    }

    public function authorizeSocket(Request $r)
    {
        $u = $this->user();
        $v = $r->validate([
            'socket_id' => ['required', 'regex:/^\d+\.\d+$/D'],
            'token' => ['required', 'string', 'max:8192'],
        ]);

        return Client::authorize($v['token'], $v['socket_id'], 'private-user.'.$u->id);
    }

    public function inbox(Request $r, ?string $action = null)
    {
        $u = $this->user();
        $v = $r->validate([
            'company' => 'sometimes|integer|min:1',
            'priority' => 'sometimes|in:critical,high,normal,low',
            'unread' => 'sometimes|boolean',
            'limit' => 'sometimes|integer|min:1|max:100',
            'cursor' => 'sometimes|string|max:1024',
            'after_id' => 'sometimes|integer|min:0',
            'user_id' => 'prohibited',
        ]);
        $refs = Access::companies($u)->pluck('id')->all();
        if (isset($v['company'])) {
            abort_unless(in_array($v['company'], $refs), 403);
            $refs = [$v['company']];
            unset($v['company']);
        }
        if ($action === 'resolve') {
            $link = $r->validate([
                'record_id' => ['required', 'regex:/^[1-9][0-9]{0,17}$/D'],
                'route_key' => ['required', Rule::in(Events::routeKeys())],
            ]);
            $record = Events::routeRecord($link['route_key'], (int) $link['record_id']);
            abort_unless($record && Access::canView($u, $link['route_key'], $record), 403);
            $url = Client::proxy($u, $refs, 'GET', 'routes/resolve', $link)['data']['url'];
            $origin = rtrim((string) config('pcns.origin'), '/');
            abort_unless(
                str_starts_with($url, $origin.'/')
                    && preg_match(
                        '#^/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$#D',
                        substr($url, strlen($origin)),
                    ),
                403,
            );

            return ['path' => substr($url, strlen($origin))];
        }

        return Client::proxy(
            $u,
            $refs,
            $r->method(),
            'notifications'.($action ? '/'.$action : ''),
            $v,
        );
    }

    private function rule($id)
    {
        $rule = DB::table('pcns_rules')->find($id);
        abort_unless($rule, 404);
        $rule->conditions = json_decode((string) $rule->conditions_json, true) ?: new \stdClass();
        $rule->recipients = DB::table('pcns_rule_recipients')->where('rule_id', $id)->get(['kind', 'ref']);
        $rule->messages = DB::table('pcns_rule_messages')
            ->where('rule_id', $id)
            ->get(['locale', 'title', 'body'])
            ->keyBy('locale');

        return $rule;
    }

    public function rules()
    {
        $u = $this->user(true);
        $companies = Access::companies($u)->pluck('id')->all();
        // Single-company app: every rule belongs to the one configured company.
        $ids = DB::table('pcns_rules')->latest('id')->pluck('id');
        $lists = Access::lookupLists($u, $companies);

        return [
            'rules' => $ids->map(fn ($id) => $this->rule($id)),
            'roles' => $lists['roles'],
            'users' => $lists['users'],
            'sectors' => $lists['sectors'],
            'audit' => DB::table('pcns_rule_audit')
                ->whereIn('rule_id', $ids)
                ->latest('id')
                ->limit(20)
                ->get(),
            'outbox' => DB::table('pcns_outbox')
                ->selectRaw('status, count(*) as total')
                ->groupBy('status')
                ->get(),
            'paused' => (bool) cache('pcns-paused'),
            'events' => Events::meta(),
        ];
    }

    public function save(Request $r, ?int $id = null)
    {
        $u = $this->user(true);

        return DB::transaction(function () use ($r, $id, $u) {
            $old = null;
            if ($id) {
                DB::table('pcns_rules')->where('id', $id)->lockForUpdate()->first();
                $old = $this->rule($id);
                abort_unless($r->integer('version') === $old->version, 409, 'Version changed');
                $r->mergeIfMissing(json_decode(json_encode($old), true));
            }
            $safe = function ($attribute, $value, $fail) use ($r) {
                $def = Events::get((string) $r->input('event_key'));
                $allowed = $def['placeholders'] ?? [];
                $check = str_replace($allowed, '', (string) $value);
                if (preg_match('/[<>{}]/', $check)) {
                    $fail('Only plain text and allowed placeholders ('.implode(' ', $allowed).') are allowed.');
                }
            };
            $v = $r->validate([
                'event_key' => ['required', Rule::in(array_keys(Events::all()))],
                'company_id' => 'nullable|integer',
                'sector_id' => 'nullable|integer',
                'priority' => 'required|in:low,normal,high,critical',
                'enabled' => 'required|boolean',
                'cooldown' => 'required|integer|min:0|max:43200',
                'reminder_minutes' => 'required|integer|min:0|max:43200',
                'escalate_minutes' => 'required|integer|min:0|max:43200',
                'recipients' => 'required|array|min:1|max:50',
                'recipients.*.kind' => 'required|in:role,user,requester,approver',
                'recipients.*.ref' => 'nullable|integer|min:1',
                'messages' => 'required|array:bn,en|required_array_keys:bn,en',
                'messages.*.title' => ['bail', 'required', 'string', 'max:150', $safe],
                'messages.*.body' => ['bail', 'required', 'string', 'max:900', $safe],
                'conditions' => 'sometimes|array',
            ]);
            $def = Events::get($v['event_key']);
            foreach ($v['recipients'] as $target) {
                abort_unless(in_array($target['kind'], $def['recipient_kinds'], true), 422);
            }
            $conditions = [];
            foreach (($v['conditions'] ?? []) as $ck => $cv) {
                abort_unless(isset($def['condition_fields'][$ck]), 422);
                if ($cv !== null && $cv !== '') {
                    abort_unless(is_numeric($cv) && (float) $cv >= 0, 422);
                    $conditions[$ck] = $cv + 0;
                }
            }
            $companyRef = (int) config('pcns.company_ref', '1');
            if (($v['company_id'] ?? null) !== null && (int) $v['company_id'] !== $companyRef) {
                abort(403);
            }
            $v['company_id'] = $companyRef;
            if ($v['sector_id'] ?? null) {
                abort_unless(
                    Schema::hasTable('erp_sectors')
                        && DB::table('erp_sectors')->where('id', $v['sector_id'])->exists(),
                    422,
                );
            }
            if ($old && $old->priority === 'critical') {
                abort_unless(Access::isSuperAdmin($u), 403);
            }
            if (($v['reminder_minutes'] ?? 0) > 0 && ! ($def['reminder_allowed'] ?? false)) {
                abort(422, 'Reminders are not supported for this event.');
            }
            if ($v['escalate_minutes']) {
                abort_unless(
                    $v['reminder_minutes']
                        && $v['escalate_minutes'] >= $v['reminder_minutes']
                        && ! empty($def['escalate_event']),
                    422,
                );
            }
            $fields = collect($v)->except(['messages', 'recipients', 'conditions'])->all() + [
                'version' => ($old->version ?? 0) + 1,
                'channels' => '["inbox"]',
                'conditions_json' => json_encode((object) $conditions),
                'changed_by' => $u->id,
                'updated_at' => now(),
            ];
            if (! $id) {
                $id = DB::table('pcns_rules')->insertGetId($fields + ['created_at' => now()]);
            } else {
                DB::table('pcns_rules')->where('id', $id)->update($fields);
            }
            foreach (['messages', 'recipients'] as $t) {
                DB::table('pcns_rule_'.$t)->where('rule_id', $id)->delete();
            }
            foreach ($v['recipients'] as $target) {
                $kind = $target['kind'];
                $ref = null;
                if (in_array($kind, ['role', 'user'], true)) {
                    $ref = $target['ref'] ?? null;
                    abort_unless($ref && DB::table($kind.'s')->where('id', $ref)->exists(), 422);
                }
                DB::table('pcns_rule_recipients')->insert(compact('kind', 'ref') + ['rule_id' => $id]);
            }
            foreach ($v['messages'] as $locale => $m) {
                DB::table('pcns_rule_messages')->insert([
                    'rule_id' => $id,
                    'locale' => $locale,
                    'title' => $m['title'],
                    'body' => $m['body'],
                    'route_key' => $def['route_key'],
                ]);
            }
            DB::table('pcns_rule_audit')->insert([
                'rule_id' => $id,
                'changed_by' => $u->id,
                'changed_at' => now(),
                'version' => $fields['version'],
                'diff' => json_encode([
                    'enabled' => [$old->enabled ?? null, $fields['enabled']],
                    'priority' => [$old->priority ?? null, $fields['priority']],
                    'target_count' => count($v['recipients']),
                ]),
            ]);

            return $this->rule($id);
        });
    }

    public function preview(Request $r, int $id)
    {
        $u = $this->user(true);
        $rule = $this->rule($id);
        $recordId = (int) $r->validate(['record_id' => 'required|integer|min:1'])['record_id'];
        $record = Events::eventRecord($rule->event_key, $recordId);
        abort_unless($record, 404);
        $def = Events::get($rule->event_key);
        abort_unless(Access::canView($u, $def['route_key'], $record), 403);
        $conditions = json_decode((string) $rule->conditions_json, true) ?: [];

        return [
            'message' => Outbox::render($rule, $rule->event_key, $record),
            'recipients' => Access::resolve($rule, $rule->event_key, $record)
                ->map->only(['id', 'name'])
                ->values(),
            'matches' => Events::matches($rule->event_key, $record, $conditions)
                && Events::statusMatches($rule->event_key, $record),
        ];
    }
}
