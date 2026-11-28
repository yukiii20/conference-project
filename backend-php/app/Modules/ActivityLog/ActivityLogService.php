<?php

declare(strict_types=1);

namespace App\Modules\ActivityLog;

use App\Db\Db;

final class ActivityLogService
{
    public static function list(string $conference,array $filters):array
    {
        $where=['a.conference_id=?'];$params=[$conference];
        foreach(['actor'=>'a.actor_user_id','action'=>'a.action','from'=>'a.occurred_at >=','to'=>'a.occurred_at <='] as $key=>$column){
            if(!isset($filters[$key])||$filters[$key]==='')continue;
            if($key==='from')$where[]='a.occurred_at >= ?';elseif($key==='to')$where[]='a.occurred_at <= ?';else $where[]=$column.'=?';
            $params[]=$filters[$key];
        }
        $page=(int)($filters['page']??1);$rows=Db::query('SELECT a.id,a.occurred_at,a.actor_user_id,u.full_name AS actor_name,a.action,a.entity_type,a.entity_id,a.old_values,a.new_values FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_user_id WHERE '.implode(' AND ',$where).' ORDER BY a.occurred_at DESC LIMIT 50 OFFSET ?', [...$params,($page-1)*50]);
        return ['entries'=>$rows,'page'=>$page];
    }
}
