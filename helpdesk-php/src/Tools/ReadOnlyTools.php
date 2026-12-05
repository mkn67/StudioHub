<?php
declare(strict_types=1);
namespace StudioHub\Helpdesk\Tools;

use StudioHub\Helpdesk\{Config, Failure};
use StudioHub\Helpdesk\Agents\ToolRegistry;
use StudioHub\Helpdesk\Http\{CurlTransport, Transport};
use StudioHub\Helpdesk\Security\Actor;

/** Fixed API operations only. No caller-supplied path, identity or HTTP method. */
final class ReadOnlyTools
{
    public function __construct(private Config $config, private Transport $http) {}

    public function register(ToolRegistry $registry, array &$evidence): void
    {
        try {CurlTransport::base($this->config->get('STUDIOHUB_API_BASE_URL'),explode(',',$this->config->get('STUDIOHUB_API_HTTP_HOSTS')));} catch (Failure) {return;}
        $id = ['type'=>'integer','minimum'=>1,'maximum'=>2147483647];
        $result = ToolRegistry::object([
            'state'=>['type'=>'string','enum'=>['SUCCESS','EMPTY','AUTH_REQUIRED','FORBIDDEN','VALIDATION_ERROR','NOT_FOUND','UPSTREAM_UNAVAILABLE','TIMEOUT','CONTRACT_MISMATCH']],
            'data'=>ToolRegistry::object([
                'available'=>['type'=>'boolean'],'room_id'=>$id,
                'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),
                'pricing'=>ToolRegistry::object(array_fill_keys(['room_amount','equipment_amount','total_amount','deposit_amount'],['type'=>'integer','minimum'=>0]),['room_amount','equipment_amount','total_amount','deposit_amount']),
                'timezone'=>['type'=>'string','enum'=>['Asia/Ho_Chi_Minh']],
                'checkedAt'=>ToolRegistry::string(50),'reserved'=>['type'=>'boolean'],
                'equipmentScope'=>['type'=>'string','enum'=>['none']],
                'reason'=>['type'=>'string','enum'=>['room_occupied','equipment_insufficient']],
                'items'=>['type'=>'array','maxItems'=>5,'items'=>ToolRegistry::object([
                    'booking_id'=>$id,'booking_code'=>ToolRegistry::string(200),'room_name'=>ToolRegistry::string(200),
                    'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),
                    'status'=>['type'=>'string','enum'=>['pending','confirmed','checked_in','completed','cancelled','rejected','expired']],
                    'total_amount'=>['type'=>'integer','minimum'=>0],'deposit_amount'=>['type'=>'integer','minimum'=>0],
                ],['booking_id','booking_code','room_name','start_time','end_time','status','total_amount','deposit_amount'])],
                'page'=>['type'=>'integer','minimum'=>1,'maximum'=>1000],
                'total_items'=>['type'=>'integer','minimum'=>0],
                'paymentMode'=>['type'=>'string','enum'=>['sandbox']],
                'paymentStatus'=>['type'=>'string','enum'=>['not_retrieved']],
            ]),
        ], ['state','data']);
        if ($this->config->bool('STUDIOHUB_PUBLIC_TOOLS')) {
            $registry->add('check_room_availability',
                'Check one future interval (YYYY-MM-DD HH:mm:ss, Asia/Ho_Chi_Minh) with real rate_id from pricing. No hold, no extra equipment check.',
                ToolRegistry::object(['room_id'=>$id,'rate_id'=>$id,'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),'party_size'=>['type'=>'integer','minimum'=>1,'maximum'=>1000]], ['room_id','rate_id','start_time','end_time']),
                $result,
                function(array $args) use (&$evidence,$result): array {
                    $r = $this->availability($args);
                    try {Schema::check($r,$result);} catch (Failure) {$r=self::result('CONTRACT_MISMATCH');}
                    $evidence['availabilityResult'] = $r;
                    return $r;
                }, static fn(Actor $actor): bool=>true);

            $quoteSchema = ToolRegistry::object([
                'state'=>['type'=>'string','enum'=>['SUCCESS','EMPTY','AUTH_REQUIRED','FORBIDDEN','VALIDATION_ERROR','NOT_FOUND','UPSTREAM_UNAVAILABLE','TIMEOUT','CONTRACT_MISMATCH']],
                'data'=>ToolRegistry::object([
                    'available'=>['type'=>'boolean'],'room_id'=>$id,'room_name'=>ToolRegistry::string(150),
                    'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),
                    'reason'=>['type'=>'string','enum'=>['room_occupied','equipment_insufficient']],
                    'pricing'=>ToolRegistry::object([
                        'room_amount'=>['type'=>'integer','minimum'=>0],
                        'equipment_amount'=>['type'=>'integer','minimum'=>0],
                        'original_amount'=>['type'=>'integer','minimum'=>0],
                        'discount_amount'=>['type'=>'integer','minimum'=>0],
                        'discount_type'=>['type'=>['string','null'],'maxLength'=>30],
                        'total_amount'=>['type'=>'integer','minimum'=>0],
                        'deposit_amount'=>['type'=>'integer','minimum'=>0],
                        'remaining_amount'=>['type'=>'integer','minimum'=>0],
                    ],['room_amount','equipment_amount','original_amount','discount_amount','total_amount','deposit_amount','remaining_amount']),
                    'reserved'=>['type'=>'boolean'],
                ]),
            ],['state','data']);

            $registry->add('calculate_booking_quote',
                'Compute server-authoritative booking quote (including membership/host_loyalty discount if authenticated) without holding inventory or confirming payment.',
                ToolRegistry::object([
                    'room_id'=>$id,'rate_id'=>$id,'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),
                    'party_size'=>['type'=>'integer','minimum'=>1,'maximum'=>1000],
                    'benefit_type'=>['type'=>'string','enum'=>['none','membership','host_loyalty']],
                    'host_loyalty_policy_id'=>$id,
                ], ['room_id','rate_id','start_time','end_time']),
                $quoteSchema,
                function(array $args, Actor $actor) use (&$evidence,$quoteSchema): array {
                    $r = $this->quote($args, $actor);
                    try {Schema::check($r,$quoteSchema);} catch (Failure) {$r=self::result('CONTRACT_MISMATCH');}
                    $evidence['quoteResult'] = $r;
                    return $r;
                }, static fn(Actor $actor): bool=>true);

            $draftOutSchema = ToolRegistry::object([
                'state'=>['type'=>'string','enum'=>['SUCCESS','EMPTY','AUTH_REQUIRED','FORBIDDEN','VALIDATION_ERROR','NOT_FOUND','UPSTREAM_UNAVAILABLE','TIMEOUT','CONTRACT_MISMATCH']],
                'data'=>ToolRegistry::object([
                    'draft_id'=>ToolRegistry::string(64),
                    'room_id'=>$id,'room_name'=>ToolRegistry::string(150),
                    'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),
                    'party_size'=>['type'=>'integer','minimum'=>1,'maximum'=>1000],
                    'benefit_type'=>ToolRegistry::string(30),
                    'total_amount'=>['type'=>'integer','minimum'=>0],
                    'deposit_amount'=>['type'=>'integer','minimum'=>0],
                    'remaining_amount'=>['type'=>'integer','minimum'=>0],
                    'deep_link'=>ToolRegistry::string(180),
                    'expires_at'=>ToolRegistry::string(25),
                    'holds_inventory'=>['type'=>'boolean'],
                ]),
            ],['state','data']);

            $registry->add('create_booking_draft',
                'Create a non-binding persisted booking draft and checkout deep link for the authenticated customer after room/time selection. Never confirms or pays.',
                ToolRegistry::object([
                    'room_id'=>$id,'rate_id'=>$id,'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),
                    'party_size'=>['type'=>'integer','minimum'=>1,'maximum'=>1000],
                    'benefit_type'=>['type'=>'string','enum'=>['none','membership','host_loyalty']],
                    'host_loyalty_policy_id'=>$id,
                ], ['room_id','rate_id','start_time','end_time']),
                $draftOutSchema,
                function(array $args, Actor $actor) use (&$evidence,$draftOutSchema): array {
                    $r = $this->createDraft($args, $actor);
                    if ($r['state'] === 'AUTH_REQUIRED') {
                        $evidence['draftAuthRequired'] = true;
                        return $r;
                    }
                    try {Schema::check($r,$draftOutSchema);} catch (Failure) {$r=self::result('CONTRACT_MISMATCH');}
                    if ($r['state'] === 'SUCCESS') {
                        $evidence['bookingDraft'] = $r['data'];
                    }
                    return $r;
                }, static fn(Actor $actor): bool=>true);
        }
        if ($this->config->bool('STUDIOHUB_CUSTOMER_READ_TOOLS')) {
            $registry->add('get_my_bookings',
                'List current authenticated Customer bookings (5/page). Detail GET/refund/cancel APIs are disabled.',
                ToolRegistry::object(['page'=>['type'=>'integer','minimum'=>1,'maximum'=>1000]], []), $result,
                function(array $args, Actor $actor) use (&$evidence,$result): array {
                    $r = $this->bookings($args, $actor);
                    try {Schema::check($r,$result);} catch (Failure) {$r=self::result('CONTRACT_MISMATCH');}
                    $evidence['bookingsResult'] = $r;
                    return $r;
                }, static fn(Actor $actor): bool=>$actor->role === 'customer' && $actor->authenticated() && $actor->authorization() !== null);
        }
    }

    public function availability(array $args): array
    {
        $id=['type'=>'integer','minimum'=>1,'maximum'=>2147483647];
        Schema::check($args, ToolRegistry::object(['room_id'=>$id,'rate_id'=>$id,'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),'party_size'=>['type'=>'integer','minimum'=>1,'maximum'=>1000]],['room_id','rate_id','start_time','end_time']));
        $tz = new \DateTimeZone('Asia/Ho_Chi_Minh');
        foreach (['start_time','end_time'] as $field) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $args[$field], $tz);
            if (!$dt || $dt->format('Y-m-d H:i:s') !== $args[$field]) return self::result('VALIDATION_ERROR');
            $dates[$field] = $dt;
        }
        if ($dates['end_time'] <= $dates['start_time'] || $dates['start_time'] <= new \DateTimeImmutable('now', $tz)) return self::result('VALIDATION_ERROR');
        return $this->guard(function() use ($args): array {
            $r=$this->request('POST','/bookings/check-availability', $args + ['equipments'=>[]]);
            $code=$r['body']['error_code']??$r['body']['errors'][0]['code']??null;
            if ($r['status']===409 && in_array($code,['room_occupied','equipment_insufficient'],true)) {
                return self::result('SUCCESS',['available'=>false,'reason'=>$code,'room_id'=>$args['room_id'],'start_time'=>$args['start_time'],'end_time'=>$args['end_time']]);
            }
            $d=$this->data($r);
            if (($d['available']??null)!==true || ($d['room']['room_id']??null)!==$args['room_id']
                || ($d['start_time']??null)!==$args['start_time'] || ($d['end_time']??null)!==$args['end_time']) throw new Failure('contract_mismatch',502);
            $p=$d['pricing']??[];
            foreach (['room_amount','equipment_amount','total_amount','deposit_amount'] as $key) {
                if (!is_int($p[$key]??null) || $p[$key]<0) throw new Failure('contract_mismatch',502);
                $pricing[$key]=$p[$key];
            }
            return self::result('SUCCESS',['available'=>true,'room_id'=>$args['room_id'],'start_time'=>$args['start_time'],'end_time'=>$args['end_time'],
                'pricing'=>$pricing,'timezone'=>'Asia/Ho_Chi_Minh','checkedAt'=>date(DATE_ATOM),'reserved'=>false,'equipmentScope'=>'none']);
        });
    }

    public function bookings(array $args, Actor $actor): array
    {
        Schema::check($args,ToolRegistry::object(['page'=>['type'=>'integer','minimum'=>1,'maximum'=>1000]]));
        if (!$actor->authenticated() || $actor->authorization()===null) return self::result('AUTH_REQUIRED');
        if ($actor->role!=='customer') return self::result('FORBIDDEN');
        return $this->guard(function() use ($args,$actor): array {
            // Backend revalidates JWT/role, then listBookings scopes by the authenticated user.
            $d=$this->data($this->request('GET','/bookings?page='.($args['page']??1).'&limit=5',null,$actor->authorization()));
            if (!is_array($d['items']??null) || !array_is_list($d['items']) || count($d['items'])>5
                || !is_int($d['total_items']??null) || !is_int($d['page']??null)) throw new Failure('contract_mismatch',502);
            $items=[];
            foreach ($d['items'] as $row) {
                // Defense in depth: no mixed-tenant response, even if upstream contract changes.
                if (!is_array($row) || (!is_int($row['customer_id']??null) && !is_string($row['customer_id']??null)) || (string)$row['customer_id']!==$actor->userId) throw new Failure('forbidden',403);
                $item=[];
                foreach (['booking_id','booking_code','room_name','start_time','end_time','status','total_amount','deposit_amount'] as $key) {
                    $v=$row[$key]??null;
                    if ((!is_string($v) && !is_int($v)) || (string)$v==='' || strlen((string)$v)>200) throw new Failure('contract_mismatch',502);
                    $item[$key]=$v;
                }
                foreach(['booking_id','total_amount','deposit_amount'] as $key) {
                    if (!preg_match('/^\d+(?:\.00)?$/D',(string)$item[$key]) || (float)$item[$key]>1000000000000) throw new Failure('contract_mismatch',502);
                    $item[$key]=(int)$item[$key];
                }
                if($item['booking_id']<1) throw new Failure('contract_mismatch',502);
                foreach(['booking_code','room_name','start_time','end_time','status'] as $key) if(!is_string($item[$key])) throw new Failure('contract_mismatch',502);
                foreach(['start_time','end_time'] as $key) {
                    $dt=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$item[$key],new \DateTimeZone('Asia/Ho_Chi_Minh'));
                    if(!$dt || $dt->format('Y-m-d H:i:s')!==$item[$key]) throw new Failure('contract_mismatch',502);
                }
                if (!in_array($item['status'],['pending','confirmed','checked_in','completed','cancelled','rejected','expired'],true)) throw new Failure('contract_mismatch',502);
                $items[]=$item;
            }
            return self::result($items?'SUCCESS':'EMPTY',['items'=>$items,'page'=>$d['page'],'total_items'=>$d['total_items'],'paymentMode'=>'sandbox','paymentStatus'=>'not_retrieved']);
        });
    }

    public function quote(array $args, ?Actor $actor = null): array
    {
        $id=['type'=>'integer','minimum'=>1,'maximum'=>2147483647];
        Schema::check($args, ToolRegistry::object([
            'room_id'=>$id,'rate_id'=>$id,'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),
            'party_size'=>['type'=>'integer','minimum'=>1,'maximum'=>1000],
            'benefit_type'=>['type'=>'string','enum'=>['none','membership','host_loyalty']],
            'host_loyalty_policy_id'=>$id,
        ],['room_id','rate_id','start_time','end_time']));
        $tz = new \DateTimeZone('Asia/Ho_Chi_Minh');
        foreach (['start_time','end_time'] as $field) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $args[$field], $tz);
            if (!$dt || $dt->format('Y-m-d H:i:s') !== $args[$field]) return self::result('VALIDATION_ERROR');
            $dates[$field] = $dt;
        }
        if ($dates['end_time'] <= $dates['start_time'] || $dates['start_time'] <= new \DateTimeImmutable('now', $tz)) return self::result('VALIDATION_ERROR');
        $authHeader = ($actor !== null && $actor->authenticated()) ? $actor->authorization() : null;
        return $this->guard(function() use ($args, $authHeader): array {
            $r = $this->request('POST', '/bookings/check-availability', $args + ['equipments' => []], $authHeader);
            $code = $r['body']['error_code'] ?? $r['body']['errors'][0]['code'] ?? null;
            if ($r['status'] === 409 && in_array($code, ['room_occupied', 'equipment_insufficient'], true)) {
                return self::result('SUCCESS', ['available' => false, 'reason' => $code, 'room_id' => $args['room_id'], 'start_time' => $args['start_time'], 'end_time' => $args['end_time'], 'reserved' => false]);
            }
            $d = $this->data($r);
            $p = $d['pricing'] ?? [];
            if (($d['available'] ?? null) !== true || !is_int($p['total_amount'] ?? null) || !is_int($p['deposit_amount'] ?? null)) {
                throw new Failure('contract_mismatch', 502);
            }
            $original = is_int($p['original_amount'] ?? null) ? $p['original_amount'] : (int) $p['total_amount'];
            $discount = is_int($p['discount_amount'] ?? null) ? $p['discount_amount'] : 0;
            return self::result('SUCCESS', [
                'available'  => true,
                'room_id'    => $args['room_id'],
                'room_name'  => mb_substr((string) ($d['room']['name'] ?? ('Phòng ' . $args['room_id'])), 0, 150),
                'start_time' => $args['start_time'],
                'end_time'   => $args['end_time'],
                'pricing'    => [
                    'room_amount'      => (int) ($p['room_amount'] ?? 0),
                    'equipment_amount' => (int) ($p['equipment_amount'] ?? 0),
                    'original_amount'  => $original,
                    'discount_amount'  => $discount,
                    'discount_type'    => isset($p['discount_type']) ? (string) $p['discount_type'] : null,
                    'total_amount'     => (int) $p['total_amount'],
                    'deposit_amount'   => (int) $p['deposit_amount'],
                    'remaining_amount' => max(0, (int) $p['total_amount'] - (int) $p['deposit_amount']),
                ],
                'reserved' => false,
            ]);
        });
    }

    public function createDraft(array $args, Actor $actor): array
    {
        $id=['type'=>'integer','minimum'=>1,'maximum'=>2147483647];
        Schema::check($args, ToolRegistry::object([
            'room_id'=>$id,'rate_id'=>$id,'start_time'=>ToolRegistry::string(19),'end_time'=>ToolRegistry::string(19),
            'party_size'=>['type'=>'integer','minimum'=>1,'maximum'=>1000],
            'benefit_type'=>['type'=>'string','enum'=>['none','membership','host_loyalty']],
            'host_loyalty_policy_id'=>$id,
        ],['room_id','rate_id','start_time','end_time']));
        if (!$actor->authenticated() || $actor->authorization() === null) return self::result('AUTH_REQUIRED');
        if ($actor->role !== 'customer') return self::result('FORBIDDEN');
        $tz = new \DateTimeZone('Asia/Ho_Chi_Minh');
        foreach (['start_time','end_time'] as $field) {
            $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $args[$field], $tz);
            if (!$dt || $dt->format('Y-m-d H:i:s') !== $args[$field]) return self::result('VALIDATION_ERROR');
            $dates[$field] = $dt;
        }
        if ($dates['end_time'] <= $dates['start_time'] || $dates['start_time'] <= new \DateTimeImmutable('now', $tz)) return self::result('VALIDATION_ERROR');
        return $this->guard(function() use ($args, $actor): array {
            $r = $this->request('POST', '/booking-drafts', $args + ['equipments' => []], $actor->authorization());
            if (!in_array($r['status'], [200, 201], true)) {
                throw new Failure(match($r['status']) {401=>'authentication_required',403=>'forbidden',404=>'not_found',400,409,422=>'invalid_tool_arguments',default=>'upstream_unavailable'}, $r['status'] === 409 ? 422 : $r['status']);
            }
            if (($r['body']['status'] ?? null) !== 'success' || !is_array($r['body']['data'] ?? null)) {
                throw new Failure('contract_mismatch', 502);
            }
            $d = $r['body']['data'];
            $draftId = (string) ($d['draft_id'] ?? '');
            $roomId = (int) ($d['room_id'] ?? 0);
            if (!preg_match('/^[a-f0-9]{32,64}$/', $draftId) || $roomId < 1) {
                throw new Failure('contract_mismatch', 502);
            }
            $deepLink = "/rooms/{$roomId}/book?draftId={$draftId}";
            $quote = is_array($d['quote'] ?? null) ? $d['quote'] : [];
            if (!is_int($quote['total_amount'] ?? null) || !is_int($quote['deposit_amount'] ?? null)) {
                throw new Failure('contract_mismatch', 502);
            }
            return self::result('SUCCESS', [
                'draft_id'        => $draftId,
                'room_id'         => $roomId,
                'room_name'       => mb_substr((string) ($d['room_name'] ?? ('Phòng ' . $roomId)), 0, 150),
                'start_time'      => (string) ($d['start_time'] ?? $args['start_time']),
                'end_time'        => (string) ($d['end_time'] ?? $args['end_time']),
                'party_size'      => (int) ($d['party_size'] ?? ($args['party_size'] ?? 1)),
                'benefit_type'    => (string) ($d['benefit_type'] ?? 'none'),
                'total_amount'    => (int) $quote['total_amount'],
                'deposit_amount'  => (int) $quote['deposit_amount'],
                'remaining_amount'=> max(0, (int) $quote['total_amount'] - (int) $quote['deposit_amount']),
                'deep_link'       => $deepLink,
                'expires_at'      => (string) ($d['expires_at'] ?? ''),
                'holds_inventory' => false,
            ]);
        });
    }

    private function request(string $method, string $path, ?array $body=null, #[\SensitiveParameter] ?string $authorization=null): array
    {
        if (!(($method==='POST' && in_array($path, ['/bookings/check-availability', '/booking-drafts'], true)) || ($method==='GET' && preg_match('~^/bookings\?page=[0-9]+&limit=5$~',$path)))) throw new Failure('tool_not_allowed',403);
        $base=CurlTransport::base($this->config->get('STUDIOHUB_API_BASE_URL'),explode(',',$this->config->get('STUDIOHUB_API_HTTP_HOSTS')));
        $headers=['Accept: application/json','Content-Type: application/json'];
        if ($authorization!==null) $headers[]='Authorization: '.$authorization;
        return $this->http->request($method,$base.$path,$headers,$body,4);
    }

    private function data(array $r): array
    {
        if ($r['status']!==200) throw new Failure(match($r['status']) {401=>'authentication_required',403=>'forbidden',404=>'not_found',400,422=>'invalid_tool_arguments',default=>'upstream_unavailable'},$r['status']);
        if (($r['body']['status']??null)!=='success' || !is_array($r['body']['data']??null)) throw new Failure('contract_mismatch',502);
        return $r['body']['data'];
    }

    private function guard(callable $call): array
    {
        try {return $call();} catch (Failure $e) {return self::result(self::failureState($e));}
    }

    public static function failureState(Failure $e): string
    {
        return match (true) {
            $e->status===401=>'AUTH_REQUIRED', $e->status===403=>'FORBIDDEN', $e->status===404=>'NOT_FOUND',
            $e->status===504=>'TIMEOUT', $e->status===400 || $e->status===422=>'VALIDATION_ERROR',
            $e->status===502=>'CONTRACT_MISMATCH', default=>'UPSTREAM_UNAVAILABLE',
        };
    }
    private static function result(string $state, array $data=[]): array {return ['state'=>$state,'data'=>$data];}
}
