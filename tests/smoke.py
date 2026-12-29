import sqlite3,re,pathlib,json,subprocess,os
import atexit, tempfile, sys, uuid
from functools import partial
if len(sys.argv)!=2:
    sys.exit('Usage: python3 tests/smoke.py /path/to/littlefedi-26.11.16')
p=pathlib.Path(sys.argv[1]).resolve()/'internal/storage/migrations/001_initial.go'
os.chdir(pathlib.Path(__file__).resolve().parents[1])
text=p.read_text(); statements=re.findall(r'`(CREATE TABLE .*?)`',text,re.S)
statements += ["ALTER TABLE accounts ADD COLUMN fields_json TEXT NOT NULL DEFAULT '[]'"]
source='aklf_test_src_'+uuid.uuid4().hex[:12]
target='aklf_test_dst_'+uuid.uuid4().hex[:12]
for db in [source,target]:
    subprocess.run(['createdb',db],check=True)
    atexit.register(partial(subprocess.run,['dropdb','--if-exists',db]))
def sql(db,s): return subprocess.check_output(['psql','-X','-v','ON_ERROR_STOP=1','-d',db,'-At'],input=s,text=True)
sql(target,'\n'.join(s.rstrip(';')+';' for s in statements))
with_dir=tempfile.TemporaryDirectory(prefix='aklf-test-')
f=str(pathlib.Path(with_dir.name)/'lf.sqlite'); conn=sqlite3.connect(f)
for s in statements: conn.execute(s)
conn.commit()
users='is_locked is_active is_approved is_discoverable invisible is_admin is_confirmed hide_followers hide_followers_count hide_follows hide_follows_count'.split(); extra='ap_id nickname keys public_key email actor_type inbox shared_inbox follower_address following_address name bio raw_bio default_scope language'.split()
s='CREATE TABLE users (id uuid, local bool, inserted_at timestamp default now(),updated_at timestamp default now(),last_refreshed_at timestamp, fields jsonb[],also_known_as text[],domain_blocks text[],avatar jsonb,banner jsonb,pinned_objects jsonb,'+','.join(x+' bool' for x in users)+','+','.join(x+' text' for x in extra)+');'
s+='''CREATE TABLE objects(id bigint,data jsonb,inserted_at timestamp default now(),updated_at timestamp default now());
CREATE TABLE activities(id uuid,data jsonb,actor text,inserted_at timestamp default now());
CREATE TABLE oban_jobs(args jsonb, scheduled_at timestamp, queue text,state text);
CREATE TABLE following_relationships(id bigint, follower_id uuid, following_id uuid,state int,inserted_at timestamp default now(),updated_at timestamp default now());
CREATE TABLE user_relationships(id bigint,source_id uuid,target_id uuid,relationship_type int, inserted_at timestamp default now());
CREATE TABLE hashtags(id bigint,name text);
CREATE TABLE user_follows_hashtag(id bigint, user_id uuid, hashtag_id bigint);'''
q=lambda x:"'"+x.replace("'","''")+"'"
base='https://fedi.example'; bob='https://else.example/users/bob'; alice=base+'/users/alice'; key=subprocess.check_output(['openssl','genrsa','-traditional','2048'],text=True)
a='00000000-0000-0000-0000-000000000001'; b='00000000-0000-0000-0000-000000000002'
for x,actor,user,local in [(a,alice,'alice',True),(b,bob,'bob@else.example',False)]:
 s+='INSERT INTO users(id,ap_id,nickname,local,keys,email,is_active,is_approved,is_confirmed,follower_address) VALUES ('+','.join([q(x),q(actor),q(user),str(local),q(key) if local else 'NULL',q('a@example.test') if local else 'NULL','true','true','true',q(actor+'/followers')])+');'
s+=f"INSERT INTO following_relationships(id,follower_id,following_id,state) VALUES (1,'{b}','{a}',2); INSERT INTO user_relationships(id,source_id,target_id,relationship_type) VALUES (1,'{a}','{b}',5); INSERT INTO hashtags VALUES (1,'Akkoma'); INSERT INTO user_follows_hashtag VALUES (1,'{a}',1);"
for i,to,cc in [(1,['https://www.w3.org/ns/activitystreams#Public'],[]),(2,[],['https://www.w3.org/ns/activitystreams#Public']),(3,[alice+'/followers'],[]),(4,[bob],[]),(5,[base+'/#Public'],[]),(6,[bob],[])]:
 uri=base+f'/objects/old{i}'; o=dict(type='Note',id=uri,actor=alice,to=to,cc=cc,content='<p>Edited</p><script>evil()</script>',published='2026-01-02T03:04:05Z',tag=['Akkoma'],attachment=[dict(url=[dict(href=base+'/media/p.jpg',mediaType='image/jpeg')])]); c=dict(type='Create',object=uri,id=base+f'/activities/create{i}',to=to,cc=cc)
 if i==1: o.update(updated='2026-03-04T05:00:00Z',formerRepresentations={'orderedItems':[{'content':'before'}]})
 if i==4:o.update(inReplyTo=base+'/objects/old3')
 s+=f"INSERT INTO objects(id,data) VALUES ({i},{q(json.dumps(o))}); INSERT INTO activities(id,data,actor) VALUES ('00000000-0000-0000-0000-{100+i:012x}',{q(json.dumps(c))},'{alice}');"
 if i==1: s+=f"INSERT INTO activities(id,data,actor) VALUES ('00000000-0000-0000-1000-{100+i:012x}',{q(json.dumps(dict(type='Update',object=o)))},'{alice}');"
s+="INSERT INTO oban_jobs VALUES ('{\"activity_id\":\"106\"}','2099-01-01','activity_expiration','scheduled');"
sql(source,s)
for pg in [False,True]:
 env={**os.environ,'AKKOMA_DSN':'pgsql:dbname='+source,'LITTLEFEDI_DSN':'pgsql:dbname='+target if pg else 'sqlite:'+f}
 cmd=['php','migrate.php','--domain=fedi.example']
 refusal=subprocess.run(cmd+['--commit'],env=env,text=True,capture_output=True)
 assert refusal.returncode==3, refusal
 expected=['direct','direct','private','public','unlisted']
 for commit in [False, True]:
  report=json.loads(subprocess.check_output(cmd+(['--commit','--allow-archived-posts'] if commit else []),env=env,text=True)); print(report)
  n=sql(target,'select count(*) from accounts;').strip() if pg else conn.execute('select count(*) from accounts').fetchone()[0]; assert int(n)==(2 if commit else 0)
 def get(s):return sql(target,s).splitlines() if pg else [str(x[0]) for x in conn.execute(s)]
 assert get('select visibility from statuses order by visibility;')==expected
 assert get("select in_reply_to_id from statuses where id='old4';")==['old3']
 assert get("select count(*) from statuses where content_html like '%script%';")==['0']
 assert get("select count(*) from jobs where kind='status_expire';")==['1']
 assert get("select count(*) from follows where notify=TRUE;")==['1']
 assert get("select count(*) from mentions;")==['2']
 assert get("select count(*) from akkoma_import_archive where kind='post_history';")==['1']
 assert get("select count(*) from statuses where id='old5';")==['0']
 assert get("select count(*) from accounts where password_hash like '$2y$10$%' and private_key_pem="+q(key)+";")==['1']
