<?php

declare(strict_types=1);

namespace App\Modules\Certificates;

use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Support\Audit;
use App\Support\Crypto;

final class CertificateService
{
    private static function map(array $row):array
    {
        foreach(['layout','signatories'] as $field){
            if(is_string($row[$field]??null))$row[$field]=json_decode($row[$field],false)??($field==='layout'?(object)['name'=>(object)['y'=>260,'font_size'=>48,'color'=>'#1A1A1A']]:[]);
        }
        return $row;
    }

    public static function listTemplates(string $conference):array
    {
        $rows=Db::query('SELECT id,certificate_type,name,background_path,layout,signatories,is_active FROM certificate_templates WHERE conference_id=? ORDER BY certificate_type,created_at DESC',[$conference]);
        return array_map(self::map(...),$rows);
    }

    public static function createTemplate(string $actor,string $conference,array $input,array $context=[]):array
    {
        return Db::tx($actor,static function(Connection $c)use($actor,$conference,$input,$context):array{
            if($input['is_active'])$c->run('UPDATE certificate_templates SET is_active=FALSE WHERE conference_id=? AND certificate_type=? AND is_active=TRUE',[$conference,$input['certificate_type']]);
            $id=Crypto::uuid();
            $c->run('INSERT INTO certificate_templates(id,conference_id,certificate_type,name,layout,signatories,is_active) VALUES(?,?,?,?,?,?,?)',[
                $id,$conference,$input['certificate_type'],$input['name'],json_encode($input['layout'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),json_encode($input['signatories'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$input['is_active'],
            ]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate_template.create','entityType'=>'certificate_templates','entityId'=>$id,'newValues'=>['certificate_type'=>$input['certificate_type'],'name'=>$input['name']],'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
            return ['id'=>$id];
        });
    }

    public static function updateTemplate(string $actor,string $conference,string $id,array $input,array $context=[]):void
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conference,$id,$input,$context):void{
            $current=$c->first('SELECT id FROM certificate_templates WHERE id=? AND conference_id=? LIMIT 1 FOR UPDATE',[$id,$conference]);
            if(!$current)throw new NotFoundError('This certificate template does not exist.');
            if($input['is_active'])$c->run('UPDATE certificate_templates SET is_active=FALSE WHERE conference_id=? AND certificate_type=? AND is_active=TRUE AND id<>?',[$conference,$input['certificate_type'],$id]);
            $c->run('UPDATE certificate_templates SET name=?,layout=?,signatories=?,is_active=? WHERE id=? AND conference_id=?',[
                $input['name'],json_encode($input['layout'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),json_encode($input['signatories'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),$input['is_active'],$id,$conference,
            ]);
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conference,'action'=>'certificate_template.update','entityType'=>'certificate_templates','entityId'=>$id,'newValues'=>['name'=>$input['name'],'is_active'=>$input['is_active']],'ipAddress'=>$context['ipAddress']??null,'userAgent'=>$context['userAgent']??null]);
        });
    }
}
