<?php

declare(strict_types=1);

namespace App\Modules\EmailWebhooks;

use App\Db\Db;
use App\Core\JsString;

/** Port of server/src/modules/emailWebhooks/service.ts. */
final class EmailWebhookService
{
    private const BOUNCE_EVENTS=['hard_bounce','invalid_email','blocked','error'];

    private static function classify(mixed $payload): ?array
    {
        $get=static function(string $key)use($payload):mixed{
            if(is_array($payload))return $payload[$key]??null;
            if($payload instanceof \ArrayAccess)return $payload->offsetExists($key)?$payload[$key]:null;
            if($payload instanceof \stdClass)return $payload->{$key}??null;
            return null;
        };
        $event=is_string($get('event'))?strtolower($get('event')):'';
        $raw=is_string($get('message-id'))?$get('message-id'):'';
        $messageId=preg_replace('/^<|>$/','',trim($raw))??'';
        if($messageId==='')return null;
        if($event==='delivered')return ['messageId'=>$messageId,'status'=>'delivered'];
        if(in_array($event,self::BOUNCE_EVENTS,true)){
            $why=$get('reason');$why=is_string($why)&&trim($why)!==''?trim($why):str_replace('_',' ',$event);
            return ['messageId'=>$messageId,'status'=>'bounced','reason'=>JsString::slice('Brevo: '.$why,0,1000)];
        }
        return null;
    }

    /** @param list<mixed> $events */
    public static function apply(array $events): int
    {
        $changed=0;
        foreach($events as $event){$outcome=self::classify($event);if($outcome===null)continue;
            $ids=[$outcome['messageId'],'<'.$outcome['messageId'].'>'];
            $result=$outcome['status']==='delivered'
                ? Db::run("UPDATE email_logs SET status='delivered' WHERE provider_message_id IN (?,?) AND status='sent'",$ids)
                : Db::run("UPDATE email_logs SET status='bounced',error_message=? WHERE provider_message_id IN (?,?) AND status IN ('sent','delivered')",[$outcome['reason'],...$ids]);
            $changed+=$result->affectedRows;
        }
        return $changed;
    }
}
