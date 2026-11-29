<?php

declare(strict_types=1);

namespace App\Modules\Feedback;

use App\Core\BadRequestError;
use App\Core\ConflictError;
use App\Core\DbError;
use App\Core\ForbiddenError;
use App\Core\NotFoundError;
use App\Db\Connection;
use App\Db\Db;
use App\Email\EmailQueue;
use App\Support\Audit;
use App\Support\Timezone;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class FeedbackService
{
    private const BUILTIN=[
        ['key'=>'overall','kind'=>'rating','prompt'=>'Overall, how would you rate the conference?','position'=>1,'is_required'=>true],
        ['key'=>'organisation','kind'=>'rating','prompt'=>'How well was the conference organised?','position'=>2,'is_required'=>false],
        ['key'=>'venue','kind'=>'rating','prompt'=>'How would you rate the venue?','position'=>3,'is_required'=>false],
        ['key'=>'sessions','kind'=>'rating','prompt'=>'How would you rate the sessions overall?','position'=>4,'is_required'=>false],
        ['key'=>'best_session','kind'=>'session','prompt'=>'Which session did you enjoy most?','position'=>5,'is_required'=>false],
        ['key'=>'comments','kind'=>'text','prompt'=>'Any other comments or suggestions?','position'=>1000,'is_required'=>false],
    ];
    private const ELIGIBLE="SELECT ca.user_id FROM conference_attendance ca WHERE ca.conference_id=?
        UNION SELECT sc.user_id FROM session_chairs sc JOIN conference_sessions s ON s.id=sc.session_id WHERE s.conference_id=? AND s.status<>'cancelled'
        UNION SELECT sa.user_id FROM submission_authors sa JOIN presentations p ON p.submission_id=sa.submission_id WHERE p.conference_id=? AND p.status<>'cancelled' AND sa.user_id IS NOT NULL
        UNION SELECT p.presenter_user_id FROM presentations p WHERE p.conference_id=? AND p.status<>'cancelled' AND p.presenter_user_id IS NOT NULL";

    private static function utc(mixed $value): ?DateTimeImmutable
    {
        if($value===null||$value==='')return null;
        return $value instanceof DateTimeInterface?DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC')):new DateTimeImmutable((string)$value,new DateTimeZone('UTC'));
    }
    private static function iso(mixed $value): ?string{return self::utc($value)?->format('Y-m-d\TH:i:s.v\Z');}
    private static function conference(Connection $db,string $id):array
    {
        $row=$db->first('SELECT id,name,slug,code,timezone,end_date FROM conferences WHERE id=? AND deleted_at IS NULL LIMIT 1',[$id]);
        if(!$row)throw new NotFoundError('This conference does not exist.');return $row;
    }
    private static function survey(Connection $db,string $conference,bool $lock=false):?array
    {return $db->first('SELECT * FROM feedback_surveys WHERE conference_id=? LIMIT 1'.($lock?' FOR UPDATE':''),[$conference]);}
    private static function questionRows(string $survey,?Connection $conn=null):array
    {
        $rows=($conn??Db::pool())->query('SELECT id,position,builtin_key,kind,prompt,options,is_required FROM feedback_questions WHERE survey_id=? ORDER BY position,created_at',[$survey]);
        return array_map(static function(array $q):array{$options=is_array($q['options'])?$q['options']:json_decode((string)$q['options'],true);return ['id'=>$q['id'],'position'=>(int)$q['position'],'builtin_key'=>$q['builtin_key'],'kind'=>$q['kind'],'prompt'=>$q['prompt'],'options'=>is_array($options)?$options:[],'is_required'=>(bool)$q['is_required']];},$rows);
    }
    private static function accepting(array $survey):bool
    {$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));$open=self::utc($survey['opens_at']??null);$close=self::utc($survey['closes_at']??null);return (bool)$survey['is_open']&&$open!==null&&$close!==null&&$open<=$now&&$now<$close;}
    private static function dto(array $s):array
    {return ['id'=>$s['id'],'title'=>$s['title'],'intro'=>$s['intro'],'is_open'=>(bool)$s['is_open'],'opens_at'=>self::iso($s['opens_at']),'closes_at'=>self::iso($s['closes_at']),'allow_anonymous'=>(bool)$s['allow_anonymous'],'accepting_responses'=>self::accepting($s)];}
    private static function eligibleParams(string $id):array{return [$id,$id,$id,$id];}
    private static function count(string $sql,array $params):int{return (int)(Db::pool()->first($sql,$params)['c']??0);}
    private static function eligible(string $conference,string $user):bool
    {return Db::pool()->first('SELECT 1 FROM ('.self::ELIGIBLE.') e WHERE e.user_id=? LIMIT 1',[...self::eligibleParams($conference),$user])!==null;}
    private static function today(string $zone):string{return Timezone::localDateKey($zone);}
    private static function questionsForInsert(Connection $c,string $survey,array $questions):void
    {foreach($questions as $i=>$q)$c->run('INSERT INTO feedback_questions (id,survey_id,position,builtin_key,kind,prompt,options,is_required) VALUES (?,?,?,NULL,?,?,?,?)',[
        self::uuid(),$survey,100+$i,$q['kind'],$q['prompt'],json_encode($q['options'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),$q['is_required']]);}
    private static function uuid():string{return \App\Support\Crypto::uuid();}

    public static function admin(string $conferenceId):array
    {
        $db=Db::pool();$conf=self::conference($db,$conferenceId);$survey=self::survey($db,$conferenceId);$questions=$survey?self::questionRows($survey['id']):[];
        $eligible=self::count('SELECT COUNT(*) c FROM ('.self::ELIGIBLE.') e',self::eligibleParams($conferenceId));
        $invited=$survey?self::count('SELECT COUNT(*) c FROM feedback_invitations WHERE survey_id=?',[$survey['id']]):0;
        $responses=$survey?self::count('SELECT COUNT(*) c FROM feedback_responses WHERE survey_id=?',[$survey['id']]):0;
        $notInvited=$survey?self::pendingCount($conferenceId,$survey['id']):$eligible;
        $quota=self::quota();
        return ['survey'=>$survey?self::dto($survey):null,'questions'=>$questions,'builtin_questions'=>array_map(static fn($q)=>['key'=>$q['key'],'kind'=>$q['kind'],'prompt'=>$q['prompt'],'is_required'=>$q['is_required']],self::BUILTIN),
            'stats'=>['eligible'=>$eligible,'invited'=>$invited,'responses'=>$responses,'not_invited'=>$notInvited],'quota'=>$quota,
            'conference'=>['end_date'=>(string)$conf['end_date'],'has_ended'=>self::today($conf['timezone'])>=(string)$conf['end_date']]];
    }
    private static function sameCustom(array $old,array $next):bool
    {$old=array_values(array_map(static fn($q)=>[$q['kind'],$q['prompt'],$q['options'],$q['is_required']],array_filter($old,static fn($q)=>$q['builtin_key']===null)));$next=array_values(array_map(static fn($q)=>[$q['kind'],$q['prompt'],$q['options'],$q['is_required']],$next));return $old===$next;}
    public static function save(string $actor,string $conferenceId,array $input,array $ctx):array
    {
        self::conference(Db::pool(),$conferenceId);$opens=$input['opens_at']?self::utc($input['opens_at']):null;$closes=$input['closes_at']?self::utc($input['closes_at']):null;
        Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$input,$ctx,$opens,$closes):void{
            $existing=self::survey($c,$conferenceId,true);
            if(!$existing){$id=self::uuid();$c->run('INSERT INTO feedback_surveys (id,conference_id,title,intro,opens_at,closes_at,allow_anonymous,created_by) VALUES (?,?,?,?,?,?,?,?)',[$id,$conferenceId,$input['title'],$input['intro'],$opens,$closes,$input['allow_anonymous'],$actor]);
                foreach(self::BUILTIN as $q)$c->run('INSERT INTO feedback_questions (id,survey_id,position,builtin_key,kind,prompt,options,is_required) VALUES (?,?,?,?,?, ?, JSON_ARRAY(), ?)',[self::uuid(),$id,$q['position'],$q['key'],$q['kind'],$q['prompt'],$q['is_required']]);
                self::questionsForInsert($c,$id,$input['custom_questions']);Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'feedback.survey_create','entityType'=>'feedback_surveys','entityId'=>$id,'newValues'=>$input,...$ctx]);return;}
            if((bool)$existing['is_open']&&(!$opens||!$closes))throw new BadRequestError('An open survey needs both an opening and a closing date. Close it first to clear them.');
            $questions=self::questionRows($existing['id'],$c);
            if(!self::sameCustom($questions,$input['custom_questions'])){if((int)($c->first('SELECT COUNT(*) c FROM feedback_responses WHERE survey_id=?',[$existing['id']])['c']??0)>0)throw new ConflictError("People have already answered, so the questions can't change any more. You can still edit the title, introduction, dates and anonymity.");
                $c->run('DELETE FROM feedback_questions WHERE survey_id=? AND builtin_key IS NULL',[$existing['id']]);self::questionsForInsert($c,$existing['id'],$input['custom_questions']);}
            $c->run('UPDATE feedback_surveys SET title=?,intro=?,opens_at=?,closes_at=?,allow_anonymous=? WHERE id=?',[$input['title'],$input['intro'],$opens,$closes,$input['allow_anonymous'],$existing['id']]);
            $old=[...self::dto($existing),'custom_questions'=>array_values(array_filter($questions,static fn($q)=>$q['builtin_key']===null))];
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'feedback.survey_update','entityType'=>'feedback_surveys','entityId'=>$existing['id'],'oldValues'=>$old,'newValues'=>$input,...$ctx]);
        });return self::admin($conferenceId);
    }
    public static function setOpen(string $actor,string $conferenceId,bool $open,array $ctx):array
    {
        Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$open,$ctx):void{$s=self::survey($c,$conferenceId,true);if(!$s)throw new NotFoundError('Create the survey first.');if($open&&(!$s['opens_at']||!$s['closes_at']))throw new BadRequestError('Set the opening and closing dates before opening the survey.');if((bool)$s['is_open']===$open)return;
            $c->run('UPDATE feedback_surveys SET is_open=? WHERE id=?',[$open,$s['id']]);Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>$open?'feedback.survey_open':'feedback.survey_close','entityType'=>'feedback_surveys','entityId'=>$s['id'],'oldValues'=>['is_open'=>(bool)$s['is_open']],'newValues'=>['is_open'=>$open],...$ctx]);});return self::admin($conferenceId);
    }

    private static function quota():array
    {$used=self::count("SELECT COUNT(*) c FROM email_logs WHERE status IN ('queued','sending','sent') AND queued_at>=UTC_DATE()",[]);return ['dailyLimit'=>300,'usedToday'=>$used,'remainingToday'=>max(0,300-$used)];}
    private static function pendingCount(string $conference,string $survey):int
    {return self::count("SELECT COUNT(*) c FROM users u WHERE u.id IN (SELECT e.user_id FROM (".self::ELIGIBLE.") e) AND u.status='active'
        AND NOT EXISTS(SELECT 1 FROM feedback_invitations fi WHERE fi.survey_id=? AND fi.user_id=u.id)
        AND NOT EXISTS(SELECT 1 FROM feedback_responses fr WHERE fr.survey_id=? AND fr.user_id=u.id)",[...self::eligibleParams($conference),$survey,$survey]);}
    private static function closeLocal(mixed $value,string $zone):string
    {$date=self::utc($value);$fmt=new \IntlDateFormatter('en-GB',\IntlDateFormatter::MEDIUM,\IntlDateFormatter::SHORT,$zone);return (string)$fmt->format($date);}
    public static function invite(string $actor,string $conferenceId,array $ctx):array
    {
        $db=Db::pool();$conf=self::conference($db,$conferenceId);$s=self::survey($db,$conferenceId);if(!$s)throw new NotFoundError('Create the survey first.');if(!self::accepting($s))throw new BadRequestError('Invitations can only be sent while the survey is open (inside its dates).');
        if(self::today($conf['timezone'])<(string)$conf['end_date'])throw new BadRequestError('Invitations can be sent from the last day of the conference ('.$conf['end_date'].').');
        $quota=self::quota();if($quota['remainingToday']<=0)throw new ConflictError("Today's email limit (".$quota['dailyLimit'].") is used up. Try again tomorrow.");
        $sql="SELECT u.id,u.email,u.full_name FROM users u WHERE u.id IN (SELECT e.user_id FROM (".self::ELIGIBLE.") e) AND u.status='active'
            AND NOT EXISTS(SELECT 1 FROM feedback_invitations fi WHERE fi.survey_id=? AND fi.user_id=u.id)
            AND NOT EXISTS(SELECT 1 FROM feedback_responses fr WHERE fr.survey_id=? AND fr.user_id=u.id) ORDER BY u.full_name,u.id LIMIT ?";
        $recipients=$db->query($sql,[...self::eligibleParams($conferenceId),$s['id'],$s['id'],$quota['remainingToday']]);
        $template=$db->first("SELECT subject FROM email_templates WHERE conference_id IS NULL AND template_key='feedback_invitation' LIMIT 1");
        $link=rtrim((string)\App\Core\Env::get('APP_URL'),'/').'/portal/feedback?c='.$conf['id'];$closes=self::closeLocal($s['closes_at'],$conf['timezone']);$sent=0;
        Db::tx($actor,static function(Connection $c)use($actor,$conferenceId,$s,$conf,$recipients,$template,$link,$closes,$ctx,&$sent):void{
            foreach($recipients as $r){$ins=$c->run('INSERT IGNORE INTO feedback_invitations (id,survey_id,user_id) VALUES (?,?,?)',[self::uuid(),$s['id'],$r['id']]);if($ins->affectedRows!==1)continue;
                $data=['full_name'=>$r['full_name'],'conference_name'=>$conf['name'],'conference_code'=>$conf['code'],'link'=>$link,'closes_at'=>$closes];
                EmailQueue::queue($c,['userId'=>$r['id'],'conferenceId'=>$conferenceId,'recipientEmail'=>$r['email'],'templateKey'=>'feedback_invitation','subject'=>$template?EmailQueue::render($template['subject'],$data):'Feedback: '.$conf['name'],'templateData'=>$data,'entityType'=>'feedback_surveys','entityId'=>$s['id']]);$sent++;}
            Audit::insert($c,['actorUserId'=>$actor,'conferenceId'=>$conferenceId,'action'=>'feedback.invite','entityType'=>'feedback_surveys','entityId'=>$s['id'],'newValues'=>['sent'=>$sent],...$ctx]);
        });$after=self::quota();return ['sent'=>$sent,'still_to_invite'=>self::pendingCount($conferenceId,$s['id']),'quota'=>$after];
    }
    private static function loadPublicSessions(string $conference):array
    {$rows=Db::query("SELECT id,title,starts_at FROM conference_sessions WHERE conference_id=? AND status IN ('published','ongoing','completed') ORDER BY starts_at,title",[$conference]);foreach($rows as &$r)$r['starts_at']=self::iso($r['starts_at']);unset($r);return $rows;}
    private static function hasResponded(string $survey,string $user):bool
    {return self::count('SELECT COUNT(*) c FROM feedback_responses WHERE survey_id=? AND user_id=?',[$survey,$user])>0;}
    private static function openSurvey(string $conference,string $user):array
    {$s=self::survey(Db::pool(),$conference);if(!$s||!self::accepting($s))throw new NotFoundError("This conference's feedback survey isn't open right now.");if(!self::eligible($conference,$user))throw new ForbiddenError('Only people who took part in the conference (checked in, chaired or presented) can give feedback.');return $s;}
    public static function form(string $conference,string $user):array
    {$c=self::conference(Db::pool(),$conference);$s=self::openSurvey($conference,$user);return ['conference'=>['id'=>$c['id'],'name'=>$c['name']],'survey'=>self::dto($s),'questions'=>self::questionRows($s['id']),'sessions'=>self::loadPublicSessions($conference),'responded'=>self::hasResponded($s['id'],$user)];}

    public static function submit(string $conference,string $user,array $input):array
    {
        $s=self::openSurvey($conference,$user);if($input['is_anonymous']&&!$s['allow_anonymous'])throw new BadRequestError('This survey does not accept anonymous answers.');if(self::hasResponded($s['id'],$user))throw new ConflictError('You have already given feedback for this conference. Thank you!');
        $questions=self::questionRows($s['id']);$byId=[];foreach($questions as $q)$byId[$q['id']]=$q;$sessionIds=array_column(self::loadPublicSessions($conference),'id');$seen=[];$rows=[];$fields=[];
        foreach($input['answers'] as $a){$q=$byId[$a['question_id']]??null;if(!$q)throw new BadRequestError('One of the answers is for a question that is not in this survey.');if(isset($seen[$q['id']]))throw new BadRequestError('Each question can only be answered once.');$seen[$q['id']]=true;
            $r=['question_id'=>$q['id'],'rating'=>null,'text_value'=>null,'choice_value'=>null,'session_id'=>null];
            if($q['kind']==='rating'&&($a['rating']??null)!==null)$r['rating']=$a['rating'];if($q['kind']==='text'&&!empty($a['text']))$r['text_value']=$a['text'];
            if($q['kind']==='choice'&&!empty($a['choice'])){if(!in_array($a['choice'],$q['options'],true))$fields[$q['id']]='Pick one of the listed options.';$r['choice_value']=$a['choice'];}
            if($q['kind']==='session'&&!empty($a['session_id'])){if(!in_array($a['session_id'],$sessionIds,true))$fields[$q['id']]='Pick a session from the programme.';$r['session_id']=$a['session_id'];}
            if($r['rating']!==null||$r['text_value']!==null||$r['choice_value']!==null||$r['session_id']!==null)$rows[]=$r;
        }
        foreach($questions as $q)if($q['is_required']&&!array_filter($rows,static fn($r)=>$r['question_id']===$q['id']))$fields[$q['id']]='Please answer this question.';
        if($fields)throw new BadRequestError('Some answers need attention.',$fields);
        try{Db::tx($user,static function(Connection $c)use($conference,$user,$s,$rows,$input):void{$response=self::uuid();$c->run('INSERT INTO feedback_responses (id,survey_id,conference_id,user_id,is_anonymous) VALUES (?,?,?,?,?)',[$response,$s['id'],$conference,$user,$input['is_anonymous']]);foreach($rows as $r)$c->run('INSERT INTO feedback_answers (id,response_id,question_id,rating,text_value,choice_value,session_id) VALUES (?,?,?,?,?,?,?)',[self::uuid(),$response,$r['question_id'],$r['rating'],$r['text_value'],$r['choice_value'],$r['session_id']]);});}
        catch(DbError $e){if($e->errno===1062)throw new ConflictError('You have already given feedback for this conference. Thank you!');throw $e;}
        return ['message'=>'Thank you for your feedback!'];
    }

    private static function resultData(string $conference):array
    {
        $c=self::conference(Db::pool(),$conference);$s=self::survey(Db::pool(),$conference);if(!$s)throw new NotFoundError('There is no feedback survey for this conference yet.');$questions=self::questionRows($s['id']);
        $responseRows=Db::query('SELECT r.id,r.submitted_at,IF(r.is_anonymous,NULL,u.full_name) respondent_name FROM feedback_responses r JOIN users u ON u.id=r.user_id WHERE r.survey_id=? ORDER BY r.submitted_at',[$s['id']]);$responses=[];
        foreach($responseRows as $r)$responses[]=['id'=>$r['id'],'submitted_at'=>self::iso($r['submitted_at']),'respondent_name'=>$r['respondent_name']];
        $answers=Db::query('SELECT a.response_id,a.question_id,a.rating,a.text_value,a.choice_value,a.session_id FROM feedback_answers a JOIN feedback_responses r ON r.id=a.response_id WHERE r.survey_id=?',[$s['id']]);
        $sessions=Db::query('SELECT id,title FROM conference_sessions WHERE conference_id=?',[$conference]);$titles=[];foreach($sessions as $row)$titles[$row['id']]=$row['title'];
        return ['conference'=>$c,'survey'=>$s,'questions'=>$questions,'responses'=>$responses,'answers'=>$answers,'sessionTitles'=>$titles];
    }
    private static function buildResults(array $questions,array $responses,array $answers,array $titles):array
    {
        $responseBy=[];foreach($responses as $r)$responseBy[$r['id']]=$r;$by=[];foreach($answers as $a)if(isset($responseBy[$a['response_id']]))$by[$a['question_id']][]=$a;$out=[];
        usort($questions,static fn($a,$b)=>$a['position']<=>$b['position']);
        foreach($questions as $q){$list=$by[$q['id']]??[];$r=$q;
            if($q['kind']==='rating'){$values=[];foreach($list as $a)if($a['rating']!==null&&(int)$a['rating']>=1&&(int)$a['rating']<=5)$values[]=(int)$a['rating'];$dist=[0,0,0,0,0];foreach($values as $v)$dist[$v-1]++;$r['answered']=count($values);$r['average']=$values?round(array_sum($values)/count($values),2,PHP_ROUND_HALF_UP):null;$r['distribution']=$dist;}
            elseif($q['kind']==='choice'){$counts=array_fill_keys($q['options'],0);$answered=0;foreach($list as $a)if($a['choice_value']!==null){$answered++;if(array_key_exists($a['choice_value'],$counts))$counts[$a['choice_value']]++;}$r['answered']=$answered;$r['counts']=[];foreach($counts as $label=>$count)$r['counts'][]=['label'=>$label,'count'=>$count];}
            elseif($q['kind']==='session'){$counts=[];foreach($list as $a)if($a['session_id'])$counts[$a['session_id']]=($counts[$a['session_id']]??0)+1;$r['answered']=array_sum($counts);$r['counts']=[];foreach($counts as $id=>$count)$r['counts'][]=['session_id'=>$id,'label'=>$titles[$id]??'Removed session','count'=>$count];usort($r['counts'],static fn($a,$b)=>$b['count']<=>$a['count']?:strcmp($a['label'],$b['label']));}
            else{$comments=[];foreach($list as $a)if($a['text_value']!==null&&trim($a['text_value'])!==''){$response=$responseBy[$a['response_id']];$comments[]=['text'=>trim($a['text_value']),'submitted_at'=>$response['submitted_at'],'respondent_name'=>$response['respondent_name']];}usort($comments,static fn($a,$b)=>strcmp($b['submitted_at'],$a['submitted_at']));$r['answered']=count($comments);$r['comments']=$comments;}
            $out[]=$r;
        }return $out;
    }
    public static function results(string $conference):array
    {$d=self::resultData($conference);$results=self::buildResults($d['questions'],$d['responses'],$d['answers'],$d['sessionTitles']);$overall=null;foreach($results as $q)if($q['builtin_key']==='overall'&&$q['kind']==='rating')$overall=$q['average'];return ['survey'=>self::dto($d['survey']),'response_count'=>count($d['responses']),'eligible_count'=>self::count('SELECT COUNT(*) c FROM ('.self::ELIGIBLE.') e',self::eligibleParams($conference)),'overall_average'=>$overall,'questions'=>$results];}
    public static function xlsx(string $conference):string
    {
        $d=self::resultData($conference);$results=self::buildResults($d['questions'],$d['responses'],$d['answers'],$d['sessionTitles']);$book=new Spreadsheet();$summary=$book->getActiveSheet();$summary->setTitle('Summary');$headers=['Question','Type','Answers','Average (1-5)','1','2','3','4','5','Breakdown'];
        foreach($headers as $i=>$v)$summary->setCellValueExplicit(Coordinate::stringFromColumnIndex($i+1).'1',$v,DataType::TYPE_STRING);$summary->getStyle('1:1')->getFont()->setBold(true);
        foreach($results as $i=>$q){$row=$i+2;$vals=match($q['kind']){'rating'=>[$q['prompt'],'Rating',$q['answered'],$q['average']??'',...$q['distribution'],''],'choice'=>[$q['prompt'],'Choice',$q['answered'],'','','','','','',implode('; ',array_map(static fn($x)=>$x['label'].': '.$x['count'],$q['counts']))],'session'=>[$q['prompt'],'Best session',$q['answered'],'','','','','','',implode('; ',array_map(static fn($x)=>$x['label'].': '.$x['count'],$q['counts']))],default=>[$q['prompt'],'Text',$q['answered'],'','','','','','','']};foreach($vals as $ci=>$v){$cell=Coordinate::stringFromColumnIndex($ci+1).$row;if(is_string($v))$summary->setCellValueExplicit($cell,$v,DataType::TYPE_STRING);else $summary->setCellValue($cell,$v);}}
        foreach([50,14,10,14,6,6,6,6,6,60] as $i=>$width)$summary->getColumnDimension(Coordinate::stringFromColumnIndex($i+1))->setWidth($width);
        $sheet=$book->createSheet();$sheet->setTitle('Responses');$headers=['Submitted','Respondent'];foreach($results as $q)$headers[]=$q['prompt'];foreach($headers as $i=>$v)$sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i+1).'1',$v,DataType::TYPE_STRING);$sheet->getStyle('1:1')->getFont()->setBold(true);
        $answerMap=[];foreach($d['answers'] as $a){$v=$a['rating']??$a['text_value']??$a['choice_value']??($a['session_id']?($d['sessionTitles'][$a['session_id']]??'Removed session'):null);if($v!==null)$answerMap[$a['response_id']][$a['question_id']]=$v;}
        $fmt=new \IntlDateFormatter('en-GB',\IntlDateFormatter::MEDIUM,\IntlDateFormatter::SHORT,$d['conference']['timezone']);foreach($d['responses'] as $ri=>$response){$row=$ri+2;$submitted=self::utc($response['submitted_at']);$sheet->setCellValueExplicit('A'.$row,(string)$fmt->format($submitted),DataType::TYPE_STRING);$sheet->setCellValueExplicit('B'.$row,$response['respondent_name']??'Anonymous',DataType::TYPE_STRING);foreach($results as $qi=>$q){$value=$answerMap[$response['id']][$q['id']]??'';$cell=Coordinate::stringFromColumnIndex($qi+3).$row;if($q['kind']==='rating'&&$value!=='')$value=(int)$value;if(is_string($value))$sheet->setCellValueExplicit($cell,$value,DataType::TYPE_STRING);else $sheet->setCellValue($cell,$value);}}
        $sheet->getColumnDimension('A')->setWidth(20);$sheet->getColumnDimension('B')->setWidth(24);foreach($results as $i=>$q)$sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i+3))->setWidth($q['kind']==='text'?50:24);
        $tmp=tempnam(sys_get_temp_dir(),'feedback-');if($tmp===false)throw new \RuntimeException('Could not create a feedback workbook.');try{(new Xlsx($book))->save($tmp);$bytes=file_get_contents($tmp);return $bytes===false?'':$bytes;}finally{$book->disconnectWorksheets();@unlink($tmp);}
    }


    public static function mine(string $user):array
    {
        $rows=Db::query('SELECT fs.id,fs.conference_id,c.name AS conference_name,c.slug AS conference_slug,fs.title,fs.closes_at,
                EXISTS(SELECT 1 FROM feedback_responses fr WHERE fr.survey_id=fs.id AND fr.user_id=?) AS responded
            FROM feedback_surveys fs JOIN conferences c ON c.id=fs.conference_id AND c.deleted_at IS NULL
            WHERE fs.is_open=TRUE AND fs.opens_at<=NOW(3) AND fs.closes_at>NOW(3) ORDER BY fs.closes_at',[$user]);
        $out=[];
        foreach($rows as $row){$eligible=Db::query("SELECT 1 FROM (
                SELECT ca.user_id FROM conference_attendance ca WHERE ca.conference_id=?
                UNION SELECT sc.user_id FROM session_chairs sc JOIN conference_sessions s ON s.id=sc.session_id WHERE s.conference_id=? AND s.status<>'cancelled'
                UNION SELECT sa.user_id FROM submission_authors sa JOIN presentations p ON p.submission_id=sa.submission_id WHERE p.conference_id=? AND p.status<>'cancelled' AND sa.user_id IS NOT NULL
                UNION SELECT p.presenter_user_id FROM presentations p WHERE p.conference_id=? AND p.status<>'cancelled' AND p.presenter_user_id IS NOT NULL
            ) e WHERE e.user_id=? LIMIT 1",[$row['conference_id'],$row['conference_id'],$row['conference_id'],$row['conference_id'],$user]);
            if(!$eligible)continue;$row['closes_at']=self::iso($row['closes_at']);$row['responded']=(bool)$row['responded'];unset($row['id']);$out[]=$row;}
        return $out;
    }
}
