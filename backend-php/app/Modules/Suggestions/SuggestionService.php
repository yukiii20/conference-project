<?php

declare(strict_types=1);

namespace App\Modules\Suggestions;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Http\Req;
use App\Modules\PlatformSettings\PlatformSettingsService;
use App\Support\Audit;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** Port of server/src/modules/suggestions/service.ts. */
final class SuggestionService
{
    private const PAGE_SIZE=20;
    private const EXPORT_LIMIT=5000;

    private static function clean(string $value): string
    {
        static $sanitizer=null;
        if($sanitizer===null){$config=(new HtmlSanitizerConfig())->withMaxInputLength(100000)->defaultAction(HtmlSanitizerAction::Block)->dropElement('script')->dropElement('style');$sanitizer=new HtmlSanitizer($config);}
        return trim($sanitizer->sanitize($value));
    }

    private static function filter(array $f): array
    {
        $where=[];$params=[];
        if(isset($f['status'])){$where[]='status = ?';$params[]=$f['status'];}
        if(isset($f['category'])){$where[]='category = ?';$params[]=$f['category'];}
        if(isset($f['q']) && $f['q']!==''){
            $term='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$f['q']).'%';
            $where[]="(message LIKE ? ESCAPE '\\\\' OR name LIKE ? ESCAPE '\\\\' OR email LIKE ? ESCAPE '\\\\')";
            array_push($params,$term,$term,$term);
        }
        return [$where===[]?'':' WHERE '.implode(' AND ',$where),$params];
    }

    private static function notifyAdmins(Connection $conn): void
    {
        if(!(PlatformSettingsService::get()['notify_admins_of_suggestions']??true))return;
        $last=$conn->first("SELECT queued_at FROM email_logs WHERE template_key='new_suggestion' ORDER BY queued_at DESC LIMIT 1");
        if($last!==null){$lastAt=$last['queued_at'] instanceof \DateTimeInterface?$last['queued_at']->getTimestamp():strtotime((string)$last['queued_at']);if($lastAt!==false && (microtime(true)-$lastAt)<900)return;$since=$last['queued_at'];}
        else $since='1970-01-01 00:00:00.000';
        $pending=$conn->query('SELECT category FROM suggestions WHERE created_at > ? ORDER BY created_at DESC',[$since]);
        if($pending===[])return;
        $subject=count($pending)===1?'New suggestion: '.$pending[0]['category']:count($pending).' new suggestions';
        $admins=$conn->query("SELECT u.id,u.email FROM platform_user_roles pur JOIN users u ON u.id=pur.user_id WHERE pur.role_code='admin' AND u.status='active'");
        foreach($admins as $admin)EmailQueue::queue($conn,['userId'=>$admin['id'],'recipientEmail'=>$admin['email'],'templateKey'=>'new_suggestion','subject'=>$subject,'templateData'=>['count'=>count($pending)],'entityType'=>'suggestions']);
    }

    public static function create(array $input,?string $userId,array $ctx): void
    {
        $name=isset($input['name'])?self::clean($input['name']):null;
        $message=self::clean($input['message']);$page=isset($input['page_url'])?self::clean($input['page_url']):null;
        Db::tx($userId,static function(Connection $conn)use($input,$userId,$name,$message,$page):void{
            $conn->run('INSERT INTO suggestions (name,email,category,message,page_url,user_id) VALUES (?,?,?,?,?,?)',[$name,$input['email']??null,$input['category'],$message,$page,$userId]);
            self::notifyAdmins($conn);
        });
    }

    public static function list(array $query): array
    {
        [$where,$params]=self::filter($query);$page=$query['page'];$offset=($page-1)*self::PAGE_SIZE;
        // Match the Node service's three independent pool reads.
        $rows=Db::query('SELECT * FROM suggestions'.$where.' ORDER BY created_at DESC LIMIT ? OFFSET ?', [...$params,self::PAGE_SIZE,$offset]);
        $total=Db::query('SELECT COUNT(*) AS count FROM suggestions'.$where,$params)[0]['count']??0;
        $counts=Db::query('SELECT status,COUNT(*) AS count FROM suggestions GROUP BY status');
        return ['suggestions'=>$rows,'page'=>$page,'page_size'=>self::PAGE_SIZE,'total'=>(int)$total,'counts_by_status'=>$counts];
    }

    public static function read(string $actor,string $id,array $ctx): array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$id,$ctx):array{
            $row=$conn->first('SELECT * FROM suggestions WHERE id = ? LIMIT 1 FOR UPDATE',[$id]);
            if($row===null)throw new NotFoundError('This suggestion does not exist.');
            if($row['status']!=='new')return $row;
            $conn->run("UPDATE suggestions SET status='read',handled_by=? WHERE id=?",[$actor,$id]);
            Audit::insert($conn,['actorUserId'=>$actor,'action'=>'suggestion.read','entityType'=>'suggestions','entityId'=>$id,'oldValues'=>['status'=>'new'],'newValues'=>['status'=>'read'],'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
            return array_merge($row,['status'=>'read','handled_by'=>$actor]);
        });
    }

    public static function update(string $actor,string $id,array $input,array $ctx): array
    {
        return Db::tx($actor,static function(Connection $conn)use($actor,$id,$input,$ctx):array{
            $before=$conn->first('SELECT * FROM suggestions WHERE id = ? LIMIT 1 FOR UPDATE',[$id]);
            if($before===null)throw new NotFoundError('This suggestion does not exist.');
            $status=$input['status']??$before['status'];
            $note=array_key_exists('admin_note',$input)?($input['admin_note']?self::clean($input['admin_note']):null):$before['admin_note'];
            $conn->run('UPDATE suggestions SET status=?,admin_note=?,handled_by=? WHERE id=?',[$status,$note,$actor,$id]);
            Audit::insert($conn,['actorUserId'=>$actor,'action'=>'suggestion.update','entityType'=>'suggestions','entityId'=>$id,'oldValues'=>['status'=>$before['status'],'admin_note'=>$before['admin_note']],'newValues'=>['status'=>$status,'admin_note'=>$note],'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
            return array_merge($before,['status'=>$status,'admin_note'=>$note,'handled_by'=>$actor]);
        });
    }

    public static function delete(string $actor,string $id,array $ctx): void
    {
        Db::tx($actor,static function(Connection $conn)use($actor,$id,$ctx):void{
            if($conn->first('SELECT id FROM suggestions WHERE id=? LIMIT 1',[$id])===null)throw new NotFoundError('This suggestion does not exist.');
            $conn->run('DELETE FROM suggestions WHERE id=?',[$id]);
            Audit::insert($conn,['actorUserId'=>$actor,'action'=>'suggestion.delete','entityType'=>'suggestions','entityId'=>$id,'ipAddress'=>$ctx['ipAddress']??null,'userAgent'=>$ctx['userAgent']??null]);
        });
    }

    private static function csvCell(mixed $v): string
    {
        if($v===null)$s='';elseif($v instanceof \DateTimeInterface)$s=$v->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');elseif(is_string($v))$s=preg_match('/^[=+\-@\t\r]/',$v)?"'".$v:$v;elseif(is_bool($v))$s=$v?'true':'false';elseif(is_array($v)||is_object($v))$s=json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?:'';else $s=(string)$v;
        return '"'.str_replace('"','""',$s).'"';
    }

    public static function export(array $filters): string
    {
        [$where,$params]=self::filter($filters);$header=['created_at','category','status','name','email','message','page_url','admin_note'];
        $rows=Db::query('SELECT created_at,category,status,name,email,message,page_url,admin_note FROM suggestions'.$where.' ORDER BY created_at DESC LIMIT ?', [...$params,self::EXPORT_LIMIT]);
        $lines=[implode(',',$header)];foreach($rows as $row)$lines[]=implode(',',array_map(self::csvCell(...),array_values($row)));
        return implode("\r\n",$lines);
    }
}
