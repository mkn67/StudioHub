<?php
declare(strict_types=1);
namespace StudioHub\Helpdesk\Tools;
use StudioHub\Helpdesk\{Config,Failure};
use StudioHub\Helpdesk\Http\{Transport,CurlTransport};
use StudioHub\Helpdesk\Persistence\Store;
final class PublicCatalog
{
    private ?CatalogValueLinker $linker = null;

    public function __construct(private Config $config,private Transport $http,private ?Store $store=null) {}
    public function readOnlyTools(): ReadOnlyTools {return new ReadOnlyTools($this->config,$this->http);}
    public function valueLinker(): CatalogValueLinker {return $this->linker ??= new CatalogValueLinker($this,$this->store);}
    public function enabled(): bool
    {
        if (!$this->config->bool('STUDIOHUB_PUBLIC_TOOLS')) return false;
        try { CurlTransport::base($this->config->get('STUDIOHUB_API_BASE_URL'), explode(',', $this->config->get('STUDIOHUB_API_HTTP_HOSTS'))); }
        catch (Failure) { return false; }
        // Each fixed read-only endpoint validates its response at call time.
        // Do not require a transient CLI-created file on production containers.
        return true;
    }
    public function get(string $path,array $query=[]): array
    {
        if(!preg_match('~^/(?:space-types|amenities|rooms(?:/[1-9][0-9]*(?:/(?:rates|helpdesk-facts))?)?)$~',$path))throw new Failure('tool_unavailable',503);
        $r=$this->http->request('GET',CurlTransport::base($this->config->get('STUDIOHUB_API_BASE_URL'),explode(',', $this->config->get('STUDIOHUB_API_HTTP_HOSTS'))).$path.($query?'?'.http_build_query($query):''),['Accept: application/json'],null,4);
        if($r['status']!==200)throw new Failure('catalog_unavailable',in_array($r['status'],[400,401,403,404,422,504],true)?$r['status']:503);
        if(($r['body']['status']??'')!=='success'||!is_array($r['body']['data']??null))throw new Failure('invalid_catalog_response',502);
        return $r['body']['data'];
    }
    public function search(array $args,bool $relaxOnEmpty=false): array
    {
        $query=['limit'=>5,'page'=>1];
        if(isset($args['keyword']))$query['keyword']=$args['keyword'];
        if(isset($args['people']))$query['min_capacity']=$args['people'];
        foreach (['district','min_price','max_price','rate_unit','min_area','sort'] as $key) {
            if(isset($args[$key]))$query[$key]=$key==='district'?self::normalizeDistrict((string)$args[$key]):$args[$key];
        }
        if(isset($args['space_type']) && is_string($args['space_type']) && trim($args['space_type'])!=='') {
            $spaceTypeId=$this->valueLinker()->resolveSpaceTypeId($args['space_type']);
            if($spaceTypeId!==null)$query['space_type_id']=$spaceTypeId;
            elseif(!isset($query['keyword']))$query['keyword']=trim($args['space_type']);
        }
        if(isset($args['amenity']) && is_string($args['amenity']) && trim($args['amenity'])!=='') {
            $amenityId=$this->valueLinker()->resolveAmenityId($args['amenity']);
            if($amenityId!==null)$query['amenity_id']=$amenityId;
            elseif(!isset($query['keyword']))$query['keyword']=trim($args['amenity']);
        }
        if(isset($args['available_from'],$args['available_to']) && self::isDateTime($args['available_from']) && self::isDateTime($args['available_to'])) {
            $query['available_from']=$args['available_from'];
            $query['available_to']=$args['available_to'];
        }

        $data=$this->get('/rooms',$query);if(!is_array($data['items']??null))throw new Failure('invalid_catalog_response',502);
        if($data['items']===[] && isset($query['keyword'])) {
            $fallback=self::fallbackKeyword((string)$query['keyword']);
            if($fallback!==null && $fallback!==$query['keyword']) {
                $retry=$this->get('/rooms',array_replace($query,['keyword'=>$fallback]));
                if(is_array($retry['items']??null)){$data=$retry;$query['keyword']=$fallback;}
            }
        }
        $items=$this->projectSearchItems($data['items'],$args);
        $availabilityLabel=isset($query['available_from'])?'filtered_interval':'not_checked';

        $relaxation=null;
        if($items===[] && $relaxOnEmpty) {
            $relaxation=$this->relaxEmptySearch($query,$args);
        }

        $out=['items'=>$items,'scope'=>'up to five matching active listings; not an exhaustive search','availability'=>$availabilityLabel];
        if($relaxation!==null)$out+=$relaxation;
        return $out;
    }
    /** @param int[] $roomIds */
    public function compare(array $roomIds): array
    {
        $clean=[];
        foreach($roomIds as $id) {
            if(is_int($id) && $id>0 && !in_array($id,$clean,true))$clean[]=$id;
            if(count($clean)>=3)break;
        }
        if(count($clean)<2)throw new Failure('invalid_tool_arguments',422);

        $rows=[];
        foreach($clean as $id) {
            $raw=$this->get('/rooms/'.$id);
            $projected=$this->project($raw);
            $studio=$raw['studio']??[];
            $amenities=[];
            foreach(array_slice(is_array($raw['amenities']??null)?$raw['amenities']:[],0,5) as $am) {
                if(is_string($am['name']??null))$amenities[]=$am['name'];
            }
            $rateList=[];
            foreach(array_slice(is_array($raw['rates']??null)?$raw['rates']:[],0,3) as $rt) {
                if(is_numeric($rt['unit_price']??null) && is_string($rt['rate_unit']??null)) {
                    $rateList[]=['unitPrice'=>(int)$rt['unit_price'],'rateUnit'=>mb_substr($rt['rate_unit'],0,30)];
                }
            }
            if(!isset($projected['basePrice']) && isset($rateList[0])) {
                $projected['basePrice']=$rateList[0]['unitPrice'];
                $projected['rateUnit']=$rateList[0]['rateUnit'];
            }
            $rows[]=[
                'roomId'=>$projected['roomId'],
                'name'=>$projected['name'],
                'capacity'=>$projected['capacity'],
                'area'=>is_numeric($raw['area']??null)?(float)$raw['area']:null,
                'studioName'=>is_string($studio['name']??null)?mb_substr($studio['name'],0,120):null,
                'district'=>is_string($studio['district']??null)?mb_substr($studio['district'],0,80):null,
                'rates'=>$rateList,
                'amenities'=>$amenities,
                'rules'=>is_string($raw['rules']??null)&&trim($raw['rules'])!==''?mb_substr(trim($raw['rules']),0,180):null,
                'card'=>$projected,
            ];
        }
        return ['items'=>$rows,'availability'=>'not_checked'];
    }
    private function projectSearchItems(array $rawItems,array $args): array
    {
        $items=[];
        foreach(array_slice($rawItems,0,5)as$r){
            $item=$this->project($r);
            if(isset($args['people'])&&$item['capacity']<$args['people'])continue;
            $items[]=$item;
        }
        return $items;
    }
    private function relaxEmptySearch(array $query,array $args): ?array
    {
        $filterKeys=array_intersect(array_keys($query),['keyword','space_type_id','amenity_id','min_capacity','district','min_price','max_price','min_area','available_from']);
        if(count($filterKeys)<2)return null;

        $probes=[];
        if(isset($query['available_from'])) {
            $q=$query;unset($q['available_from'],$q['available_to']);
            $probes[]=['filter'=>'availability','reason'=>'bỏ lọc khung giờ trống','query'=>$q,'args'=>$args];
        }
        if(isset($query['amenity_id'])) {
            $q=$query;unset($q['amenity_id']);
            $probes[]=['filter'=>'amenity','reason'=>'bỏ bớt yêu cầu tiện ích đi kèm','query'=>$q,'args'=>$args];
        }
        if(isset($query['max_price']) && is_numeric($query['max_price']) && (int)$query['max_price']>0) {
            $bumped=(int)round((int)$query['max_price']*1.4);
            $probes[]=['filter'=>'max_price','reason'=>'nâng ngân sách tối đa lên '.number_format($bumped,0,',','.').' ₫','query'=>array_replace($query,['max_price'=>$bumped]),'args'=>array_replace($args,['max_price'=>$bumped])];
        }
        if(isset($query['min_area']) && is_numeric($query['min_area']) && (float)$query['min_area']>15) {
            $smaller=max(10,(int)round((float)$query['min_area']*0.7));
            $probes[]=['filter'=>'min_area','reason'=>'giảm nhẹ diện tích tối thiểu xuống '.$smaller.' m²','query'=>array_replace($query,['min_area'=>$smaller]),'args'=>$args];
        }
        if(isset($query['district'])) {
            $q=$query;unset($q['district']);
            $a=$args;unset($a['district']);
            $probes[]=['filter'=>'district','reason'=>'mở rộng sang các khu vực khác','query'=>$q,'args'=>$a];
        }
        if(isset($query['district'],$query['max_price'])) {
            $q=$query;unset($q['district'],$q['max_price']);
            $q['sort']='price_asc';
            $a=$args;unset($a['district'],$a['max_price']);
            $probes[]=['filter'=>'district_and_budget','reason'=>'mở rộng khu vực và sắp xếp theo mức giá thấp nhất','query'=>$q,'args'=>$a];
        }

        foreach(array_slice($probes,0,3) as $probe) {
            try {
                $retry=$this->get('/rooms',$probe['query']);
                if(is_array($retry['items']??null)) {
                    $found=$this->projectSearchItems($retry['items'],$probe['args']);
                    if($found!==[]) {
                        return [
                            'relaxedFilter'=>$probe['filter'],
                            'relaxedReason'=>$probe['reason'],
                            'relaxedItems'=>array_slice($found,0,3),
                        ];
                    }
                }
            } catch (\Throwable) {
                // Keep search safe on transport errors or strict mocks.
            }
        }
        return null;
    }
    private static function isDateTime(mixed $v): bool
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$v)===1;
    }
    private static function normalizeDistrict(string $raw): string
    {
        $trimmed=trim($raw);
        $norm=\StudioHub\Helpdesk\Retrieval\LexicalRetriever::normalize($trimmed);
        if(preg_match('/^q(?:uan)?\.?\s*(\d{1,2})$/',$norm,$m))return 'Quận '.$m[1];
        $map=['binh thanh'=>'Bình Thạnh','phu nhuan'=>'Phú Nhuận','thu duc'=>'Thủ Đức','tan binh'=>'Tân Bình','tan phu'=>'Tân Phú','go vap'=>'Gò Vấp','binh tan'=>'Bình Tân'];
        return $map[$norm] ?? $trimmed;
    }
    private static function fallbackKeyword(string $raw): ?string
    {
        $norm=\StudioHub\Helpdesk\Retrieval\LexicalRetriever::normalize($raw);
        foreach(['podcast'=>'podcast','thu am'=>'recording','san pham'=>'cyclorama','chup anh'=>'cyclorama','quay phim'=>'green screen','phong xanh'=>'green screen','thoi trang'=>'lookbook','chup mau'=>'lookbook','ban hang'=>'livestream','hoi thao'=>'workshop','su kien'=>'workshop'] as $needle=>$mapped) {
            if(str_contains($norm,$needle))return $mapped;
        }
        return null;
    }
    private function project(mixed $r): array
    {
        if(!is_array($r))throw new Failure('invalid_catalog_response',502);
        if(!is_numeric($r['room_id']??null)||!is_string($r['name']??null)||!is_numeric($r['capacity']??null))throw new Failure('invalid_catalog_response',502);
        $item=['roomId'=>(string)(int)$r['room_id'],'name'=>mb_substr($r['name'],0,150),'capacity'=>(int)$r['capacity'],'description'=>mb_substr((string)($r['description']??''),0,400)];
        $rate=$r['display_rate']??null;
        if($rate!==null) {
            if(!is_array($rate) || !is_int($rate['unit_price']??null) || $rate['unit_price']<0 || !in_array($rate['rate_unit']??null,['hour','session','half_day','day','week','month'],true))throw new Failure('invalid_catalog_response',502);
            $item['basePrice']=$rate['unit_price'];$item['rateUnit']=$rate['rate_unit'];
        }
        if (is_string($r['thumbnail_url'] ?? null)) {
            $thumb = trim($r['thumbnail_url']);
            if ($thumb !== '' && mb_strlen($thumb) <= 255 && str_starts_with($thumb, '/') && !str_starts_with($thumb, '//')) {
                $item['thumbnailUrl'] = $thumb;
            }
        }
        $studio = $r['studio'] ?? null;
        if (is_array($studio)) {
            if (is_string($studio['name'] ?? null) && trim($studio['name']) !== '') {
                $item['studioName'] = mb_substr(trim($studio['name']), 0, 150);
            }
            if (is_string($studio['district'] ?? null) && trim($studio['district']) !== '') {
                $item['district'] = mb_substr(trim($studio['district']), 0, 100);
            }
        }
        return $item;
    }
    public function resolve(string $query): array
    {
        $normalize=\StudioHub\Helpdesk\Retrieval\LexicalRetriever::normalize(...);
        $needle=preg_replace('/^(?:phong|studio)\s+/','',$normalize($query));
        if($needle==='')throw new Failure('invalid_tool_arguments',422);
        $data=$this->get('/rooms',['keyword'=>$query,'limit'=>20,'page'=>1]);
        if(!is_array($data['items']??null))throw new Failure('invalid_catalog_response',502);
        $exact=[];$partial=[];
        foreach(array_slice($data['items'],0,20) as $row) {
            $item=$this->project($row);$name=$normalize($item['name']);
            if($name===$needle)$exact[]=$item;
            elseif(!array_filter(explode(' ',$needle),static fn($token)=>!str_contains($name,$token)))$partial[]=$item;
        }
        $items=$exact ?: $partial;
        return ['match'=>count($items)===1?'unique':($items?'ambiguous':'empty'),'items'=>array_slice($items,0,5)];
    }
    public static function nameMatches(string $query,string $name): bool
    {
        $needle=preg_replace('/^(?:phong|studio)\s+/','',\StudioHub\Helpdesk\Retrieval\LexicalRetriever::normalize($query));
        $name=\StudioHub\Helpdesk\Retrieval\LexicalRetriever::normalize($name);
        return $needle!=='' && !array_filter(explode(' ',$needle),static fn($token)=>!str_contains($name,$token));
    }
    public function details(int $id): array
    {
        $room=$this->project($this->get('/rooms/'.$id));
        if($room['roomId']!==(string)$id)throw new Failure('invalid_catalog_response',502);
        return $room+['availability'=>'not_checked'];
    }
    public function publicContact(int $roomId): array
    {
        $data = $this->get('/rooms/'.$roomId);
        $studio = $data['studio'] ?? null;
        if ((string)($data['room_id'] ?? '') !== (string)$roomId || !is_array($studio)
            || !is_int($data['studio_id'] ?? null) || $data['studio_id'] < 1
            || ($studio['studio_id'] ?? null) !== $data['studio_id']
            || !is_string($studio['name'] ?? null) || trim($studio['name']) === '') {
            throw new Failure('invalid_catalog_response', 502);
        }
        // Only studios.phone and studios.public_email are published business contact. Never use host_* or users.*.
        $raw = $studio['phone'] ?? null;
        $phone = is_string($raw) && preg_match('/^\+?[0-9 ().-]{8,30}$/D', $raw)
            ? preg_replace('/[ ().-]/', '', $raw) : null;
        if ($phone !== null && !preg_match('/^\+?[0-9]{8,15}$/D', $phone)) $phone = null;
        $rawEmail = $studio['public_email'] ?? null;
        $publicEmail = is_string($rawEmail) && trim($rawEmail) !== '' && mb_strlen(trim($rawEmail)) <= 254 && filter_var(trim($rawEmail), FILTER_VALIDATE_EMAIL)
            ? trim($rawEmail) : null;
        return ['studioId'=>$data['studio_id'], 'studioName'=>mb_substr($studio['name'],0,150),
            'roomId'=>$roomId, 'publicPhone'=>$phone, 'publicEmail'=>$publicEmail];
    }
    public function facts(int $id): array
    {
        $data=$this->get('/rooms/'.$id.'/helpdesk-facts');
        if (($data['roomId']??null)!==(string)$id || !is_string($data['text']??null)
            || mb_strlen($data['text'])>16000 || !is_array($data['missingFields']??null)
            || !array_is_list($data['missingFields']) || count($data['missingFields'])>30
            || !is_string($data['checkedAt']??null)) throw new Failure('invalid_catalog_response',502);
        foreach($data['missingFields'] as $field)if(!is_string($field)||strlen($field)>100)throw new Failure('invalid_catalog_response',502);
        return array_intersect_key($data,array_flip(['roomId','text','missingFields','checkedAt']));
    }
    public function rates(int $id): array
    {
        $rows=$this->get('/rooms/'.$id.'/rates');$out=[];
        if(!array_is_list($rows))throw new Failure('invalid_catalog_response',502);
        foreach(array_slice($rows,0,10)as$r){
            if(!is_numeric($r['unit_price']??null)||!is_string($r['rate_unit']??null))throw new Failure('invalid_catalog_response',502);
            $item=['unitPrice'=>(int)$r['unit_price'],'rateUnit'=>mb_substr($r['rate_unit'],0,30),'currency'=>'VND'];
            foreach(['rate_id','unit_minutes','minimum_units','maximum_units'] as $key) {
                if(isset($r[$key])) {
                    if(!is_int($r[$key]) || $r[$key]<0)throw new Failure('invalid_catalog_response',502);
                    $item[$key]=$r[$key];
                }
            }
            foreach(['effective_from','effective_to'] as $key)if(isset($r[$key])) {
                if(!is_string($r[$key]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$r[$key]))throw new Failure('invalid_catalog_response',502);
                $item[$key]=$r[$key];
            }
            $out[]=$item;
        }
        return ['roomId'=>(string)$id,'rates'=>$out,'quote'=>false,'checkedAt'=>date(DATE_ATOM)];
    }
}
