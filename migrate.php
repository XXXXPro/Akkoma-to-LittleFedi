<?php
declare(strict_types=1);
// Akkoma v3.10.4 -> littleFedi 26.11.16. Run only with PHP CLI.
if (PHP_SAPI !== 'cli') exit(1);
$autoload=__DIR__.'/vendor/autoload.php';
if (!is_file($autoload)) { fwrite(STDERR, "Dependencies missing. Run composer install --no-dev in the converter directory.\n"); exit(2); }
require $autoload;
final class MigrationProblem extends RuntimeException {}
const PUBLIC_AS = 'https://www.w3.org/ns/activitystreams#Public';
function flag($v): bool { return in_array($v, [true,1,'1','t','true'], true); }
function json($v): string { return json_encode($v, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE); }
function decode(?string $v): array { return $v === null ? [] : (json_decode($v,true,512,JSON_THROW_ON_ERROR) ?? []); }
function ts(?string $s): ?string { return $s ? (new DateTimeImmutable($s))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u') : null; }
function uid(string $time): string {
    $t = new DateTimeImmutable($time); $h = sprintf('%012x', max(0,(int)$t->format('Uv'))); $r=bin2hex(random_bytes(10));
    return substr($h,0,8).'-'.substr($h,8).'-7'.substr($r,0,3).'-'.dechex(8+(hexdec($r[3])&3)).substr($r,4,3).'-'.substr($r,7,12);
}
function sourceUuid(string $id): string {
    if (preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD',$id)) return strtolower($id);
    $legacy=strlen($id)<18;
    if ($legacy && !ctype_digit($id)) throw new MigrationProblem('Invalid legacy activity ID');
    $n=array_fill(0,16,0);
    for ($k=0;$k<strlen($id);$k++) {
        $carry=strpos('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz',$id[$k]);
        if($carry===false) throw new MigrationProblem('Invalid FlakeId');
        for($j=15;$j>=0;$j--) { $carry+=($legacy?10:62)*$n[$j]; $n[$j]=$carry&255; $carry>>=8; }
        if($carry) throw new MigrationProblem('Activity ID overflow');
    }
    $h=bin2hex(pack('C*',...$n));
    return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20);
}
function akkomaId(string $uuid): string {
    $hex=str_replace('-','',$uuid); $bytes=array_values(unpack('C*',hex2bin($hex)));
    $alphabet=substr($hex,0,16)==='0000000000000000'?'0123456789':'0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    $radix=strlen($alphabet); $out='';
    do {
        $rem=0; $nonzero=false;
        foreach($bytes as &$byte) { $n=$rem*256+$byte; $byte=intdiv($n,$radix); $rem=$n%$radix; $nonzero=$nonzero||$byte!==0; }
        unset($byte);
        $out=$alphabet[$rem].$out;
    } while($nonzero);
    return $out;
}
function web($v): ?string { return is_string($v) && preg_match('~^https?://[^\s]+$~iD',$v) && parse_url($v,PHP_URL_HOST) && !parse_url($v,PHP_URL_USER) ? $v : null; }
function apLink($v): ?string {
    if (is_string($v)) return web($v);
    if (!is_array($v)) return null;
    if (array_is_list($v)) { foreach ($v as $x) if ($u=apLink($x)) return $u; return null; }
    return web($v['href']??null) ?? apLink($v['url']??null);
}
function connect(string $prefix): PDO {
    return new PDO(getenv($prefix.'_DSN') ?: throw new MigrationProblem('Set the '.$prefix.'_DSN environment variable before running the converter.'),getenv($prefix.'_USER') ?: null,getenv($prefix.'_PASSWORD') ?: null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
}
function insert(PDO $db,string $table,array $row): void {
    global $operation; $operation='insert into '.$table;
    static $cache=[];
    $key=$table.':'.implode(',',array_keys($row));
    $s=$cache[$key]??=$db->prepare('INSERT INTO '.$table.' ('.implode(',',array_keys($row)).') VALUES ('.implode(',',array_fill(0,count($row),'?')).')');
    foreach(array_values($row) as $i=>$v) $s->bindValue($i+1,$v,match(gettype($v)){'boolean'=>PDO::PARAM_BOOL,'integer'=>PDO::PARAM_INT,'NULL'=>PDO::PARAM_NULL,default=>PDO::PARAM_STR});
    $s->execute();
    $operation='';
}
// Use the source snapshot and bounded PostgreSQL cursor batches, not offset pagination.
function rows(PDO $db,string $sql): Generator {
    global $operation,$ref; $ref=''; $operation='open source query';
    $db->exec('DECLARE migration_cursor NO SCROLL CURSOR FOR '.$sql);
    $operation='';
    while (true) {
        $operation='fetch source rows'; $ref='';
        $batch=$db->query('FETCH FORWARD 500 FROM migration_cursor')->fetchAll();
        $operation='';
        if (!$batch) break;
        yield from $batch;
    }
    $operation='close source query'; $db->exec('CLOSE migration_cursor'); $operation='';
}
function audience(array $o,array $a,array $accounts,string $base): array {
    $to=$o['to']??[]; $cc=$o['cc']??[];
    if (!is_array($to)||!is_array($cc)||!empty($o['bto'])||!empty($o['bcc'])||!empty($o['audience'])||!empty($o['listMessage'])) return [null,[]];
    if (flag($o['directMessage']??false) && (in_array(PUBLIC_AS,$to,true)||in_array(PUBLIC_AS,$cc,true))) return [null,[]];
    if (in_array(PUBLIC_AS,$to,true)) return ['public',[]];
    if (in_array(PUBLIC_AS,$cc,true)) return ['unlisted',[]];
    $local=$base.'/#Public';
    // Requested compatibility mapping: local means non-federating, not login-only.
    if (in_array($local,$to,true)||in_array($local,$cc,true)) return $a['domain']===null ? ['local',[]] : [null,[]];
    $vis='direct'; $rec=[];
    foreach(array_merge($to,$cc) as $u) {
        if (!is_string($u)) return [null,[]];
        if ($u===$a['actor_uri']) continue;
        if ($u===$a['followers_uri'] && $u!=='') { $vis='private'; continue; }
        if (!isset($accounts[$u])) return [null,[]];
        $rec[$u]=true;
    }
    return [$vis,$rec];
}
function archive(PDO $db,string $kind,string|int $source,array $payload): void { insert($db,'akkoma_import_archive',['kind'=>$kind,'source_id'=>$source,'payload'=>json($payload)]); }
function mapId(PDO $db,string $kind,string $uri,string $id): void { insert($db,'akkoma_import_ids',['kind'=>$kind,'uri'=>$uri,'target_id'=>$id]); }
date_default_timezone_set('UTC');
$opts=getopt('', ['domain:','commit','archive-world-readable','allow-archived-posts']);
$host=$opts['domain']??'';
if (!is_string($host)||!preg_match('/^[a-z0-9][a-z0-9.-]*[a-z0-9]$/D',$host)) {fwrite(STDERR,"Usage: php migrate.php --domain=fedi.example [--commit [--allow-archived-posts]] [--archive-world-readable]\n");exit(2);}
$base='https://'.$host;
$stage='Akkoma database connection'; $ref=''; $operation='';
try {
    umask(0077);
    $src=connect('AKKOMA');
    $stage='littleFedi database connection'; $dst=connect('LITTLEFEDI');
    if ($src->getAttribute(PDO::ATTR_DRIVER_NAME)!=='pgsql'||!in_array($dst->getAttribute(PDO::ATTR_DRIVER_NAME),['pgsql','sqlite'],true)) throw new MigrationProblem('Use PostgreSQL for AKKOMA_DSN and PostgreSQL or SQLite for LITTLEFEDI_DSN.');
    $src->beginTransaction(); $src->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
    $src->exec("SET LOCAL TIME ZONE 'UTC'");
    $dst->beginTransaction();
    if ($dst->getAttribute(PDO::ATTR_DRIVER_NAME)==='pgsql') $dst->exec("SET LOCAL TIME ZONE 'UTC'");
    $stage='target preflight';
    foreach(['accounts','statuses','follows','blocks','mutes','account_domain_blocks','domain_blocks','mentions','tags','home_feed','media_attachments','polls','followed_tags','jobs'] as $table) {
        $operation='check target table '.$table;
        if ($dst->query('SELECT 1 FROM '.$table.' LIMIT 1')->fetchColumn()!==false) throw new MigrationProblem("Target table '$table' already contains rows. Use a fresh littleFedi database initialized with the migrate command.");
    }
    $operation='create import archive and ID map';
    $dst->exec('CREATE TABLE akkoma_import_archive (kind TEXT NOT NULL, source_id TEXT NOT NULL, payload TEXT NOT NULL, PRIMARY KEY(kind,source_id))');
    $dst->exec('CREATE TABLE akkoma_import_ids (kind TEXT NOT NULL, uri TEXT NOT NULL, target_id TEXT NOT NULL, PRIMARY KEY(kind,uri))');
    $operation='';
    $cfg=HTMLPurifier_Config::createDefault(); $cfg->set('Cache.DefinitionImpl',null); $purifier=new HTMLPurifier($cfg);
    $accounts=[]; $byId=[]; $ignoredUsers=[]; $ignoredActors=[]; $ignoredPosts=[]; $emails=[]; $counts=[];
    $stage='accounts';
    foreach(rows($src,'SELECT *, to_jsonb(fields) AS fields_json, to_jsonb(also_known_as) AS aliases_json, to_jsonb(domain_blocks) AS domains_json FROM users ORDER BY inserted_at,id') as $r) {
        $ref=(string)$r['id']; $uri=web($r['ap_id']); $local=flag($r['local']);
        $reason=$local ? (!flag($r['is_active'])?'users_skipped_deactivated':(trim($r['email']??'')===''?'users_skipped_no_email':null)) : null;
        if($reason!==null) {
            $ignoredUsers[$ref]=true;
            if($uri!==null) $ignoredActors[$uri]=true;
            $counts[$reason]=($counts[$reason]??0)+1;
            continue;
        }
        if (!$uri) {
            if($local) throw new MigrationProblem('Local user has no valid actor URI');
            archive($dst,'account_without_actor',$ref,array_intersect_key($r,array_flip(['id','nickname','name','bio','inserted_at','updated_at','ap_id','public_key'])));
            continue;
        }
        $name=$r['nickname']; $domain=null;
        if (!$name && $local && $uri===$base.'/relay') $name='_akkoma_relay';
        if (!$name) $name=basename(parse_url($uri,PHP_URL_PATH)??'') ?: '_actor_'.substr(hash('sha256',$uri),0,12);
        if (!$local) { $split=explode('@',ltrim($name,'@'),2); $name=$split[0]; $domain=strtolower($split[1]??parse_url($uri,PHP_URL_HOST)); }
        elseif (parse_url($uri,PHP_URL_HOST)!==$host) throw new MigrationProblem('The local actor hostname does not match --domain. Use the existing Akkoma actor hostname; do not rewrite the actor ID.');
        $created=ts($r['inserted_at']); $updated=ts($r['updated_at'])??$created; $id=uid($created);
        $key=$r['keys']?:null; $public=$r['public_key']??'';
        if ($key!==null) {
            $p=openssl_pkey_get_private($key); $details=$p===false?false:openssl_pkey_get_details($p);
            if (!$details || $details['type']!==OPENSSL_KEYTYPE_RSA) throw new MigrationProblem('users.keys is not a readable RSA private PEM. Restore the original key from a trusted backup; do not generate a replacement during migration.');
            $public=$details['key'];
        }
        $email=$local && trim($r['email']??'')!=='' ? strtolower(trim($r['email'])) : null;
        if ($email!==null && isset($emails[$email])) throw new MigrationProblem('Two local users have the same email after trimming and case normalization. Resolve the duplicate on a staging copy of the source.');
        if ($email!==null) $emails[$email]=true;
        $service=($local && (empty($r['nickname'])||flag($r['invisible']))) || in_array($r['actor_type'],['Service','Application'],true);
        if ($local && $key===null && (!$service || $email!==null)) throw new MigrationProblem('The local account has no users.keys private key. Restore its original RSA key before importing.');
        $active=flag($r['is_active']); $approved=flag($r['is_approved']);
        $aliases=decode($r['aliases_json']);
        $row=['id'=>$id,'created_at'=>$created,'updated_at'=>$updated,'username'=>$name,'domain'=>$domain,'actor_uri'=>$uri,
            'inbox_uri'=>web($r['inbox'])??($local?$uri.'/inbox':null),'shared_inbox_uri'=>web($r['shared_inbox'])??($local?$base.'/inbox':null),
            'outbox_uri'=>$local?$uri.'/outbox':null,'followers_uri'=>web($r['follower_address'])??($local?$uri.'/followers':null),
            'following_uri'=>web($r['following_address'])??($local?$uri.'/following':null),'public_key_pem'=>$public,'private_key_pem'=>$key,
            'display_name'=>$r['name'],'note'=>$purifier->purify($r['bio']??''),'note_source'=>$r['raw_bio'],
            'avatar'=>apLink(decode($r['avatar'])),'header'=>apLink(decode($r['banner'])),
            'avatar_remote'=>apLink(decode($r['avatar'])),'header_remote'=>apLink(decode($r['banner'])),
            'default_post_visibility'=>in_array($r['default_scope'],['public','unlisted','private','direct','local'],true)?$r['default_scope']:'private',
            'default_post_language'=>$r['language']?:'en','public_key_id'=>$local?$uri.'#main-key':'',
            'first_seen_at'=>$created,'hide_follower_counts'=>flag($r['hide_followers_count'])||flag($r['hide_follows_count']),
            'manually_approves_followers'=>flag($r['is_locked']),'locked'=>flag($r['is_locked']),
            'suspended_at'=>$active?null:$updated,'fetched_at'=>$local?null:ts($r['last_refreshed_at']),
            'email'=>$email,'password_hash'=>$local?password_hash(bin2hex(random_bytes(32)),PASSWORD_BCRYPT,['cost'=>10]):null,
            'also_known_as'=>json($aliases),'discovery'=>flag($r['is_discoverable'])&&!flag($r['invisible']),
            'is_admin'=>$local&&flag($r['is_admin']),'approved'=>$approved,'email_verified'=>$email!==null&&flag($r['is_confirmed']),
            'hide_followers'=>flag($r['hide_followers'])||flag($r['hide_followers_count']),
            'hide_following'=>flag($r['hide_follows'])||flag($r['hide_follows_count']),
            'is_service_actor'=>$service,'is_bot'=>in_array($r['actor_type'],['Service','Application'],true),'fields_json'=>json(array_map(fn($f)=>['name'=>$f['name']??'','value'=>$purifier->purify($f['value']??'')],decode($r['fields_json'])))];
        insert($dst,'accounts',$row); mapId($dst,'actor',$uri,$id);
        $accounts[$uri]=array_intersect_key($row,array_flip(['id','username','domain','actor_uri','followers_uri']))+['pins'=>decode($r['pinned_objects'])]; $byId[$ref]=$id;
        foreach(decode($r['domains_json']) as $d) if($d!=='') insert($dst,'account_domain_blocks',['id'=>uid($created),'created_at'=>$created,'account_id'=>$id,'domain'=>$d]);
        $counts['accounts']=($counts['accounts']??0)+1;
        if($local && $uri!==$base.'/users/'.$name) $counts['local_actor_needs_route_review']=($counts['local_actor_needs_route_review']??0)+1;
    }
    $stage='relationships'; $notify=[]; $hide=[];
    foreach(rows($src,'SELECT * FROM user_relationships WHERE relationship_type IN (1,2,3,4,5)') as $r) {
        $ref=(string)$r['id']; $a=$byId[$r['source_id']]??null; $b=$byId[$r['target_id']]??null;
        if(isset($ignoredUsers[$r['source_id']])||isset($ignoredUsers[$r['target_id']])) continue;
        if(!$a||!$b) { archive($dst,'relationship',$ref,$r); continue; }
        $t=ts($r['inserted_at']); $type=(int)$r['relationship_type'];
        if($type===5) {$notify[$b][$a]=$r;continue;}
        if($type===3) {$hide[$a][$b]=$r;continue;}
        if($type===1) insert($dst,'blocks',['id'=>uid($t),'created_at'=>$t,'account_id'=>$a,'target_account_id'=>$b]);
        else $mutes[$a][$b]=['id'=>uid($t),'created_at'=>$t,'account_id'=>$a,'target_account_id'=>$b,'hide_notifications'=>$type===4||($mutes[$a][$b]['hide_notifications']??false)];
    }
    foreach($mutes??[] as $items) foreach($items as $r) insert($dst,'mutes',$r);
    foreach(rows($src,<<<'SQL'
SELECT f.*, (SELECT a.data->>'id' FROM activities a JOIN users x ON x.id=f.follower_id JOIN users y ON y.id=f.following_id
  WHERE a.actor=x.ap_id AND a.data->>'type'='Follow' AND a.data->>'object'=y.ap_id ORDER BY a.inserted_at DESC,a.id DESC LIMIT 1) AS uri
FROM following_relationships f
SQL) as $r) {
        $ref=(string)$r['id']; $a=$byId[$r['follower_id']]??null; $b=$byId[$r['following_id']]??null; $state=(int)$r['state'];
        if(isset($ignoredUsers[$r['follower_id']])||isset($ignoredUsers[$r['following_id']])) {
            $counts['follows_skipped_excluded_user']=($counts['follows_skipped_excluded_user']??0)+1; continue;
        }
        if(!$a||!$b||!in_array($state,[1,2],true)) {archive($dst,'follow',$ref,$r);continue;}
        $t=ts($r['inserted_at']); $id=uid($t);
        insert($dst,'follows',['id'=>$id,'created_at'=>$t,'updated_at'=>ts($r['updated_at'])??$t,'account_id'=>$a,'target_account_id'=>$b,'uri'=>web($r['uri'])??$base.'/akkoma-import/follows/'.$id,'state'=>$state===2?'accepted':'pending','show_reblogs'=>!isset($hide[$a][$b]),'notify'=>isset($notify[$a][$b])]);
        unset($notify[$a][$b],$hide[$a][$b]); $counts['follows']=($counts['follows']??0)+1;
    }
    foreach([$notify,$hide] as $set) foreach($set as $items) foreach($items as $r) archive($dst,'relationship',$r['id'],$r);
    $stage='tags'; $tags=[];
    $tag=function(string $name,string $t) use(&$tags,$dst,$base): ?string {
        $name=mb_strtolower(ltrim(trim($name),'#'),'UTF-8'); if ($name==='') return null;
        if (!isset($tags[$name])) { $id=uid($t); insert($dst,'tags',['id'=>$id,'name'=>$name,'url'=>$base.'/tags/'.rawurlencode($name)]); $tags[$name]=$id; }
        return $tags[$name];
    };
    foreach(rows($src,'SELECT f.*, h.name FROM user_follows_hashtag f JOIN hashtags h ON h.id=f.hashtag_id') as $r) {
        $ref=(string)$r['id']; $t='1970-01-01 00:00:00'; $a=$byId[$r['user_id']]??null; if(isset($ignoredUsers[$r['user_id']])) continue; $id=$tag($r['name'],$t);
        if(!$a||!$id) { archive($dst,'hashtag_follow',$ref,$r); continue; }
        insert($dst,'followed_tags',['id'=>uid($t),'created_at'=>$t,'account_id'=>$a,'tag_id'=>$id]);
        $counts['hashtag_follows']=($counts['hashtag_follows']??0)+1;
    }
    $stage='expiration snapshot'; $expirations=[];
    foreach(rows($src,"SELECT args->>'activity_id' AS activity_id, scheduled_at FROM oban_jobs WHERE queue='activity_expiration' AND state IN ('scheduled','available','retryable','executing')") as $r) {
        if ($r['activity_id']===null) continue;
        $ref=(string)$r['activity_id']; $k=sourceUuid($ref); $t=ts($r['scheduled_at']);
        $expirations[$k]=isset($expirations[$k])?min($expirations[$k],$t):$t;
    }
    $stage='posts'; $posts=[]; $replies=[];
    $types=['Note','Article','Page','Question','Audio','Video','Image','Event'];
    $context=[];
    foreach(rows($src,<<<'SQL'
WITH first_creates AS (
 SELECT DISTINCT ON (a.data->>'object')
        a.data->>'object' AS object_uri, a.id AS create_id
 FROM activities a
 WHERE a.data->>'type'='Create' AND a.data->>'object' IS NOT NULL
 ORDER BY a.data->>'object', a.inserted_at, a.id
)
SELECT o.id, o.data, o.inserted_at, o.updated_at,
       c.actor, c.data AS create_data, f.create_id
FROM objects o
LEFT JOIN first_creates f ON f.object_uri=o.data->>'id'
LEFT JOIN activities c ON c.id=f.create_id
WHERE o.data->>'type' IN ('Note','Article','Page','Question','Audio','Video','Image','Event')
   OR f.create_id IS NOT NULL
ORDER BY o.inserted_at,o.id
SQL) as $r) {
        $ref=(string)$r['id']; $o=decode($r['data']); $c=decode($r['create_data']);
        $uri=web($o['id']??null); $actor=$o['actor']??$o['attributedTo']??$r['actor'];
        if((is_string($actor)&&isset($ignoredActors[$actor]))||isset($ignoredActors[$r['actor']??''])) {
            if($uri!==null) $ignoredPosts[$uri]=true;
            $counts['posts_skipped_excluded_user']=($counts['posts_skipped_excluded_user']??0)+1; continue;
        }
        $a=is_string($actor)?($accounts[$actor]??null):null;
        $vis=null; $rec=[]; $expiration=$expirations[$r['create_id']??'']??null;
        if($a) [$vis,$rec]=audience($o,$a,$accounts,$base);
        // Never synthesize a broader audience if Create and the object disagree.
        if($a && $c && audience($c,$a,$accounts,$base)[0]!==$vis) $vis=null;
        if($a && $c && in_array($vis,['private','direct'],true)) {
            [, $cr]=audience($c,$a,$accounts,$base);
            if(array_diff_key($rec,$cr)||array_diff_key($cr,$rec)) $vis=null;
        }
        if(isset($opts['archive-world-readable']) && in_array($vis,['public','unlisted','local'],true)) $vis=null;
        if(!$a||!$uri||!$vis||!in_array($o['type']??null,$types,true)||($r['actor']!==null && $r['actor']!==$actor)) {
            archive($dst,'unmapped_post',$ref,['object'=>$o,'create'=>$c,'expiration'=>$expiration]); continue;
        }
        $t=ts($o['published']??$r['inserted_at']); $edit=ts($o['updated']??null); $id=uid($t);
        // ObjectGet uses the literal path segment as the database ID.
        if($a['domain']===null && preg_match('~^'.preg_quote($base,'~').'/objects/([a-zA-Z0-9_-]{1,100})$~D',$uri,$m)) $id=$m[1];
        $source=$o['source']??null; $mime=is_array($source)?($source['mediaType']??null):null;
        $source=is_array($source)?($source['content']??null):$source;
        $permalink=$base.'/@'.$a['username'].'/'.$id;
        $expires=ts($expiration??$o['expires_at']??$c['expires_at']??null);
        if($expires && $expires<=ts('now')) {archive($dst,'expired_post',$ref,['object'=>$o,'expiration'=>$expires]);continue;}
        $ctx=$o['context']??$o['conversation']??null; if(!is_string($ctx)||$ctx==='') $ctx=$uri;
        $conversation=$context[$ctx]??=uid($t);
        $parent=is_string($o['inReplyTo']??null)?$o['inReplyTo']:null;
        insert($dst,'statuses',['id'=>$id,'uri'=>$uri,'url'=>$a['domain']===null?$permalink:(apLink($o['url']??null)??$uri),
            'created_at'=>$t,'updated_at'=>$edit??ts($r['updated_at'])??$t,'edited_at'=>$edit,'account_id'=>$a['id'],
            'content_html'=>$purifier->purify($o['content']??''),'content_source'=>is_string($source)?$source:null,
            'content_type'=>in_array($mime,['text/html','text/markdown','text/plain'],true)?$mime:'text/plain',
            'summary'=>isset($o['summary'])?strip_tags($o['summary']):null,'sensitive'=>flag($o['sensitive']??false),
            'visibility'=>$vis,'language'=>$o['language']??(isset($o['contentMap'])?array_key_first($o['contentMap']):null),
            'in_reply_to_uri'=>$parent,'conversation_id'=>$conversation,'pinned'=>array_key_exists($uri,$a['pins']), 'expires_at'=>$expires]);
        mapId($dst,'status',$uri,$id);
        if (web($c['id']??null)) mapId($dst,'create',$c['id'],$id);
        if ($r['create_id']!==null && $a['domain']===null) mapId($dst,'notice',$base.'/notice/'.akkomaId($r['create_id']),$id);
        if($expires) insert($dst,'jobs',['id'=>uid($t),'created_at'=>$t,'updated_at'=>$t,'kind'=>'status_expire',
            'payload'=>json(['status_id'=>$id]),'run_at'=>$expires.'+00:00','attempts'=>0,'max_attempts'=>10,'state'=>'queued','priority'=>0]);
        $posts[$uri]=['id'=>$id,'visibility'=>$vis,'conversation'=>$conversation,'actor'=>$actor];
        if($parent) $replies[$id]=$parent;
        if(isset($o['formerRepresentations'])) archive($dst,'post_history',$uri,$o['formerRepresentations']);
        if(in_array($vis,['public','unlisted','local'],true) && !empty($o['tag'])&&is_array($o['tag'])) {
            $linked=[];
            foreach($o['tag'] as $item) {
                if(is_string($item)) $name=$item;
                elseif(is_array($item) && ($item['type']??null)==='Hashtag') $name=$item['name']??'';
                else continue;
                if(($tagId=$tag($name,$t)) && !isset($linked[$tagId])) {insert($dst,'status_tags',['status_id'=>$id,'tag_id'=>$tagId]);$linked[$tagId]=true;}
            }
        }
        if(in_array($vis,['public','unlisted'],true)) foreach($o['tag']??[] as $mention) {
            if(is_array($mention) && ($mention['type']??null)==='Mention' && is_string($mention['href']??null) && isset($accounts[$mention['href']])) $rec[$mention['href']]=true;
        }
        foreach(array_keys($rec) as $u) {
            $m=$accounts[$u]; $acct=$m['username'].($m['domain']===null?'':'@'.$m['domain']);
            insert($dst,'mentions',['id'=>uid($t),'status_id'=>$id,'account_id'=>$m['id'],'username'=>$m['username'],'url'=>$u,'acct'=>$acct]);
        }
        foreach($o['attachment']??[] as $file) {
            if(!is_array($file) || !($u=apLink($file['url']??null))) {archive($dst,'attachment_metadata',$uri,$o['attachment']);break;}
            $first=$file['url']; if(is_array($first)&&array_is_list($first)) $first=$first[0]??null;
            $mime=$file['mediaType']??(is_array($first)?($first['mediaType']??null):null);
            $type=explode('/',$mime??'unknown')[0]; if(!in_array($type,['image','video','audio'],true)) $type='unknown';
            insert($dst,'media_attachments',['id'=>uid($t),'created_at'=>$t,'updated_at'=>$edit??$t,'status_id'=>$id,'account_id'=>$a['id'],
                'type'=>$type,'url'=>$u,'remote_url'=>$u,'preview_url'=>apLink($file['preview']??null),'description'=>$file['name']??null,'mime_type'=>$mime,'blurhash'=>$file['blurhash']??null]);
        }
        if(($o['type']??null)==='Question') {
            $multiple=isset($o['anyOf']); $choices=$o['anyOf']??$o['oneOf']??[]; $poll=uid($t);
            $deadline=ts($o['endTime']??(is_string($o['closed']??null)?$o['closed']:null));
            archive($dst,'poll_snapshot',$uri,$o);
            // Import as closed: source vote identities cannot safely be inferred from counts.
            if($choices) {
                $votes=array_sum(array_map(fn($v)=>(int)($v['replies']['totalItems']??0),$choices));
                insert($dst,'polls',['id'=>$poll,'status_id'=>$id,'expires_at'=>$deadline,'expired'=>true,'multiple'=>$multiple,'votes_count'=>$votes,'voters_count'=>(int)($o['votersCount']??0)]);
                foreach(array_values($choices) as $i=>$v) insert($dst,'poll_options',['id'=>uid($t),'poll_id'=>$poll,'position'=>$i,'title'=>$v['name']??'','votes_count'=>(int)($v['replies']['totalItems']??0)]);
            }
        }
        $counts['posts']=($counts['posts']??0)+1;
        if($vis==='local') $counts['local_posts']=($counts['local_posts']??0)+1;
    }
    $stage='reply links'; $setReply=$dst->prepare('UPDATE statuses SET in_reply_to_id=? WHERE id=?');
    foreach($replies as $ref=>$parent) if(isset($posts[$parent])) $setReply->execute([$posts[$parent]['id'],$ref]);
    $stage='post updates and boosts';
    foreach(rows($src,"SELECT id,actor,data,inserted_at FROM activities WHERE data->>'type' IN ('Update','Announce') ORDER BY inserted_at,id") as $r) {
        $ref=(string)$r['id']; $o=decode($r['data']); $obj=$o['object']??null; $uri=is_array($obj)?($obj['id']??null):$obj;
        if(isset($ignoredActors[$r['actor']??''])||(is_string($uri)&&(isset($ignoredPosts[$uri])||isset($ignoredActors[$uri])))) continue;
        if ($o['type']==='Update') {
            if (is_string($uri) && isset($accounts[$uri]) && !isset($posts[$uri])) continue;
            archive($dst,'update_activity',$ref,$o); $counts['updates_archived']=($counts['updates_archived']??0)+1; continue;
        }
        $orig=is_string($uri)?($posts[$uri]??null):null; $a=$accounts[$r['actor']]??null; $announce=web($o['id']??null);
        $vis=$a?audience($o,$a,$accounts,$base)[0]:null;
        if(!$a||!$orig||!$announce||!in_array($vis,['public','unlisted'],true)||!in_array($orig['visibility'],['public','unlisted'],true)) {archive($dst,'unmapped_boost',$ref,$o);continue;}
        $t=ts($o['published']??$r['inserted_at']); $id=uid($t);
        insert($dst,'statuses',['id'=>$id,'uri'=>$announce,'created_at'=>$t,'updated_at'=>$t,'account_id'=>$a['id'],'visibility'=>$vis,
            'content_html'=>'','boost_of_id'=>$orig['id'],'conversation_id'=>$orig['conversation']]); mapId($dst,'boost',$announce,$id);
        $counts['boosts']=($counts['boosts']??0)+1;
    }
    $stage='derived rows'; $ref='';
    $dst->exec(<<<'SQL'
INSERT INTO home_feed(account_id,status_id,author_account_id,created_at)
SELECT viewer,s.id,s.account_id,s.created_at FROM statuses s JOIN (
 SELECT s1.account_id AS viewer,s1.id AS sid FROM statuses s1 JOIN accounts a ON a.id=s1.account_id AND a.domain IS NULL
 UNION
 SELECT f.account_id,s2.id FROM statuses s2 JOIN follows f ON f.target_account_id=s2.account_id AND f.state='accepted'
 JOIN accounts a ON a.id=f.account_id AND a.domain IS NULL WHERE s2.boost_of_id IS NULL OR f.show_reblogs=TRUE
 UNION
 SELECT ft.account_id,st.status_id FROM followed_tags ft JOIN status_tags st ON st.tag_id=ft.tag_id
 JOIN statuses s3 ON s3.id=st.status_id WHERE s3.visibility IN ('public','unlisted','local','local_unlisted')
) viewers ON viewers.sid=s.id WHERE s.visibility IN ('public','unlisted','private','local','local_unlisted')
AND NOT EXISTS (SELECT 1 FROM blocks b WHERE (b.account_id=viewer AND b.target_account_id=s.account_id) OR (b.target_account_id=viewer AND b.account_id=s.account_id))
SQL);
    $dst->exec("UPDATE accounts SET statuses_count=(SELECT count(*) FROM statuses s WHERE s.account_id=accounts.id AND s.visibility<>'direct'), followers_count=(SELECT count(*) FROM follows f WHERE f.target_account_id=accounts.id AND f.state='accepted'), following_count=(SELECT count(*) FROM follows f WHERE f.account_id=accounts.id AND f.state='accepted')");
    $dst->exec('UPDATE tags SET statuses_count=(SELECT count(*) FROM status_tags st WHERE st.tag_id=tags.id)');
    $dst->exec("UPDATE statuses SET replies_count=(SELECT count(*) FROM statuses s WHERE s.in_reply_to_id=statuses.id AND s.visibility='public'), reblogs_count=(SELECT count(*) FROM statuses s WHERE s.boost_of_id=statuses.id AND s.visibility='public')");
    $counts['archive_by_kind']=$dst->query('SELECT kind,count(*) FROM akkoma_import_archive GROUP BY kind ORDER BY kind')->fetchAll(PDO::FETCH_KEY_PAIR);
    $src->rollBack();
    if(!empty($counts['local_posts'])) fwrite(STDERR,"Warning: littleFedi local posts do not federate, but anonymous web visitors may be able to read them. Verify your web access policy before cutover.\n");
    $archived=(int)($counts['archive_by_kind']['unmapped_post']??0)+(int)($counts['archive_by_kind']['unmapped_boost']??0);
    $blocked=isset($opts['commit']) && $archived>0 && !isset($opts['allow-archived-posts']);
    if(isset($opts['commit']) && !$blocked) { $dst->commit(); $mode='committed'; }
    else { $dst->rollBack(); $mode=$blocked?'commit refused: review archive counts and pass --allow-archived-posts if acceptable':'dry-run (rolled back)'; }
    echo json(['result'=>$mode,'counts'=>$counts]).PHP_EOL;
    if($blocked) exit(3);
} catch(Throwable $e) {
    if(isset($dst)&&$dst->inTransaction()) $dst->rollBack();
    if(isset($src)&&$src->inTransaction()) $src->rollBack();
    $code=(string)$e->getCode();
    $driverDetail=$e instanceof PDOException ? strtolower((string)($e->errorInfo[2]??'')) : '';
    $detail=match(true) {
        $e instanceof MigrationProblem => $e->getMessage(),
        $e instanceof JsonException => 'Could not read or write a JSON field. Check the source row for malformed JSON or invalid UTF-8.',
        $e instanceof PDOException => match($code) {
            '08001','08006','28P01','28000' => 'Connection or authentication failed. Check the DSN, credentials, database availability, and access rules.',
            '42P01','42703' => 'A required table or column is missing. Check database versions, schema/search_path and that all migrations have run.',
            '42501' => 'Database permissions are insufficient. Check source SELECT and target write/DDL privileges.',
            '42P07' => 'A converter table already exists. Use a fresh target rather than re-running on an imported database.',
            '23505' => 'A unique value collides with an existing row. Check for duplicate actor IDs, usernames, object IDs or follow URIs in the reported stage.',
            '23502','23503','23514' => 'A required value or database constraint was violated. Check the source row and target schema.',
            '40001','40P01' => 'A concurrent transaction interrupted the import. Stop both applications’ writers and retry.',
            'HY000','23000' => match(true) {
                str_ends_with($stage,'connection') => 'Could not open the database. Check the DSN, credentials, installed PDO driver, and file or socket permissions.',
                str_contains($driverDetail,'no such table') || str_contains($driverDetail,'no such column') || str_contains($driverDetail,'has no column named') => 'The SQLite target schema is incomplete or incompatible. Run littleFedi 26.11.16 migrations against the file named in LITTLEFEDI_DSN.',
                str_contains($driverDetail,'unique constraint') => 'A target row collided with a unique value. Check the reported table and source row for duplicate IDs, names or URIs.',
                str_contains($driverDetail,'locked') => 'The SQLite database is locked. Stop littleFedi and anything else writing to this file, then retry.',
                str_contains($driverDetail,'already exists') => 'A converter table already exists. Use a fresh target rather than re-running on an imported database.',
                default => 'Database operation failed. Check permissions, free space, and the target schema.',
            },
            default => 'Database operation failed. Check the identified table or stage and the database diagnostics locally.',
        },
        $e instanceof TypeError || $e instanceof ValueError => 'An unexpected field type or value was encountered. Check the identified source row against the expected Akkoma schema.',
        default => 'Unexpected failure. Check the source row and configuration for this stage.',
    };
    // Do not echo raw PDO messages: they can contain private data or key material.
    $where=$stage.($operation!==''?' / '.$operation:'');
    if($ref!=='') $where.=' / source row '.preg_replace('/[^a-z0-9_-]/i','?',(string)$ref);
    $diagnostic=get_class($e).($code!==''&&$code!=='0'?', code '.$code:'');
    fwrite(STDERR,"Migration failed ($where; $diagnostic). No target changes committed.\n$detail\n");
    exit(1);
}
