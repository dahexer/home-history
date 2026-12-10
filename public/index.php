<?php
declare(strict_types=1);

use HomeHistory\App;

require dirname(__DIR__) . '/src/helpers.php';
require dirname(__DIR__) . '/src/Database.php';
require dirname(__DIR__) . '/src/App.php';
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($autoload)) require $autoload;

ini_set('session.use_strict_mode', '1');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ini_set('session.cookie_secure', '1');
session_name('home_history_session');
session_start();

$app = new App(dirname(__DIR__));
$path = rtrim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/', '/') ?: '/';
$method = $_SERVER['REQUEST_METHOD'];

try {
    route($app, $method, $path);
} catch (Throwable $e) {
    error_log($e->__toString());
    $app->abort(500, $app->config['debug'] ? $e->getMessage() : 'Something went wrong. Please try again.');
}

function route(App $app, string $method, string $path): void
{
    if ($path === '/setup') { setup($app, $method); return; }
    if ((int)$app->db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) $app->redirect('/setup');
    if ($path === '/login') { login($app, $method); return; }
    if ($path === '/logout' && $method === 'POST') { $app->verifyCsrf(); $u=$app->user(); $app->audit($u['id']??null,'logout'); session_unset(); session_destroy(); $app->redirect('/login'); }
    if ($path === '/') { dashboard($app); return; }
    if ($path === '/history') { history($app); return; }
    if ($path === '/history/new') { entryForm($app, $method); return; }
    if (preg_match('#^/history/(\d+)/edit$#', $path, $m)) { entryForm($app, $method, (int)$m[1]); return; }
    if (preg_match('#^/history/(\d+)/followup$#', $path, $m)) { followup($app, $method, (int)$m[1]); return; }
    if (preg_match('#^/history/(\d+)/followups/(\d+)/edit$#', $path, $m)) { editFollowup($app, $method, (int)$m[1], (int)$m[2]); return; }
    if (preg_match('#^/history/(\d+)/(archive|restore)$#', $path, $m) && $method === 'POST') { archiveEntry($app,(int)$m[1],$m[2]); return; }
    if ($path === '/documents') { documents($app, $method); return; }
    if (preg_match('#^/documents/(\d+)/archive$#',$path,$m) && $method==='POST') { archiveDocument($app,(int)$m[1]); return; }
    if (preg_match('#^/files/(entry|document)/(\d+)$#', $path, $m)) { fileDownload($app,$m[1],(int)$m[2]); return; }
    if ($path === '/exports') { exports($app); return; }
    if ($path === '/exports/history.xml') { exportXml($app,'history'); return; }
    if ($path === '/exports/documents.xml') { exportXml($app,'documents'); return; }
    if ($path === '/exports/history.pdf') { exportPdf($app); return; }
    if ($path === '/settings') { settings($app, $method); return; }
    if ($path === '/users') { users($app, $method); return; }
    if (preg_match('#^/users/(\d+)/toggle$#',$path,$m) && $method==='POST') { toggleUser($app,(int)$m[1]); return; }
    if ($path === '/audit') { auditPage($app); return; }
    $app->abort(404, 'Page not found.');
}

function setup(App $app, string $method): void
{
    if ((int)$app->db->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) $app->abort(404,'Setup is already complete.');
    $error='';
    if ($method === 'POST') {
        $app->verifyCsrf(); $name=trim($_POST['name']??''); $email=strtolower(trim($_POST['email']??'')); $password=$_POST['password']??'';
        if ($name==='' || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<12) $error='Enter a name, valid email, and password of at least 12 characters.';
        else { $s=$app->db->prepare("INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,'admin')"); $s->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT)]); $app->audit((int)$app->db->lastInsertId(),'initial_admin_created','user',(int)$app->db->lastInsertId()); $app->flash('success','Administrator created. Please sign in.'); $app->redirect('/login'); }
    }
    $app->render('Create administrator','<section class="auth card"><span class="eyebrow">First-time setup</span><h1>Create your administrator</h1><p>Use a strong, unique password with at least 12 characters.</p>'.($error?'<div class="flash error">'.h($error).'</div>':'').'<form method="post">'.csrf_field($app).'<label>Name<input name="name" required autocomplete="name"></label><label>Email<input type="email" name="email" required autocomplete="email"></label><label>Password<input type="password" name="password" minlength="12" required autocomplete="new-password"></label><button>Create administrator</button></form></section>');
}

function login(App $app, string $method): void
{
    if ($app->user()) $app->redirect('/'); $error='';
    if ($method==='POST') {
        $app->verifyCsrf(); $email=strtolower(trim($_POST['email']??'')); $ip=$_SERVER['REMOTE_ADDR']??'';
        $s=$app->db->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip=? AND attempted_at > datetime('now','-15 minutes')"); $s->execute([$ip]);
        if ((int)$s->fetchColumn()>=8) $error='Too many attempts. Please wait 15 minutes.';
        else { $app->db->prepare('INSERT INTO login_attempts(email,ip) VALUES(?,?)')->execute([$email,$ip]); $s=$app->db->prepare('SELECT * FROM users WHERE email=? AND active=1'); $s->execute([$email]); $u=$s->fetch();
            if ($u && password_verify($_POST['password']??'',$u['password_hash'])) { session_regenerate_id(true); $_SESSION['user_id']=$u['id']; $_SESSION['last_seen']=time(); $app->db->prepare('DELETE FROM login_attempts WHERE ip=?')->execute([$ip]); $app->audit((int)$u['id'],'login'); $app->redirect('/'); }
            $error='The email or password is incorrect.';
        }
    }
    $app->render('Sign in','<section class="auth card"><span class="eyebrow">Welcome home</span><h1>Sign in</h1><p>Access the private history of your property.</p>'.($error?'<div class="flash error">'.h($error).'</div>':'').(!empty($_GET['expired'])?'<div class="flash warning">Your session expired.</div>':'').'<form method="post">'.csrf_field($app).'<label>Email<input type="email" name="email" required autocomplete="email"></label><label>Password<input type="password" name="password" required autocomplete="current-password"></label><button>Sign in</button></form></section>');
}

function visibilitySql(array $user, string $alias='e'): string { return $user['role']==='admin'?'1=1':$alias.".visibility='public'"; }

function dashboard(App $app): void
{
    $u=$app->requireLogin(); $p=$app->property(); $vis=visibilitySql($u); $where="archived_at IS NULL AND $vis";
    $counts=[]; foreach(['issues'=>"status!='not_applicable'",'open'=>"status IN ('open','in_progress')",'resolved'=>"status IN ('resolved','closed')",'emergencies'=>"priority='emergency'",'emergency_open'=>"priority='emergency' AND status IN ('open','in_progress')",'high'=>"priority='high'",'high_resolved'=>"priority='high' AND status IN ('resolved','closed')"] as $k=>$condition) $counts[$k]=(int)$app->db->query("SELECT COUNT(*) FROM entries e WHERE $where AND $condition")->fetchColumn();
    $duration='<div class="duration-empty">Tenancy start date has not been set.</div>';
    if ($p['tenancy_start_date']) { $tz=new DateTimeZone($p['timezone']); $start=new DateTimeImmutable($p['tenancy_start_date'],$tz); $now=new DateTimeImmutable('now',$tz); if($start<=$now){$diff=$start->diff($now);$duration='<strong>'.h((string)$diff->days).'</strong><span>total days</span><div class="duration-parts"><b>'.$diff->y.'</b> years <b>'.$diff->m.'</b> months <b>'.$diff->d.'</b> days</div>';}}
    $s=$app->db->query("SELECT * FROM entries e WHERE $where AND priority='emergency' AND status IN ('open','in_progress') ORDER BY event_at DESC"); $em=''; foreach($s as $e)$em.='<a class="emergency-row" href="/history?q='.urlencode($e['reference']).'"><b>'.h($e['reference']).' · '.h($e['title']).'</b><span>'.h(ucfirst($e['area'])).' · '.h(dt($e['event_at'])).'</span></a>'; if(!$em)$em='<p class="muted">No unresolved emergencies.</p>';
    $s=$app->db->query("SELECT * FROM entries e WHERE $where ORDER BY event_at DESC LIMIT 6"); $recent=''; foreach($s as $e)$recent.=entryCard($app,$u,$e,false); if(!$recent)$recent='<div class="empty"><p>No history has been recorded yet.</p>'.($u['role']==='admin'?'<a class="button" href="/history/new">Create first entry</a>':'').'</div>';
    $cards=''; foreach([['issues','Actionable issues'],['open','Open / in progress'],['resolved','Resolved / closed'],['emergencies','Total emergencies'],['high','High priority'],['high_resolved','High priority solved']] as [$k,$label])$cards.='<article class="stat"><strong>'.h($counts[$k]).'</strong><span>'.h($label).'</span></article>';
    $app->render('Dashboard','<div class="pagehead"><div><span class="eyebrow">'.h($p['name']).'</span><h1>Property dashboard</h1><p>A clear view of your home’s history.</p></div>'.($u['role']==='admin'?'<a class="button" href="/history/new">+ New entry</a>':'').'</div><section class="dashboard-top"><article class="duration card"><span class="eyebrow">Time in this home</span>'.$duration.'</article><article class="card emergencies"><div class="section-title"><h2>Unresolved emergencies</h2>'.badge((string)$counts['emergency_open']).'</div>'.$em.'</article></section><section class="stats">'.$cards.'</section><div class="section-title"><div><span class="eyebrow">Latest updates</span><h2>Recent history</h2></div><a href="/history">View all →</a></div><section class="timeline">'.$recent.'</section>');
}

function history(App $app): void
{
    $u=$app->requireLogin(); $params=[]; $conditions=['e.archived_at IS NULL',visibilitySql($u)];
    foreach(['area','category','priority'] as $f) if(!empty($_GET[$f])){$conditions[]="e.$f=?";$params[]=$_GET[$f];}
    if(!empty($_GET['status'])) { $map=['active'=>"e.status IN ('open','in_progress')",'solved'=>"e.status IN ('resolved','closed')",'info'=>"e.status='not_applicable'"]; if(isset($map[$_GET['status']]))$conditions[]=$map[$_GET['status']]; }
    if(!empty($_GET['q'])){$conditions[]='(e.title LIKE ? OR e.body LIKE ? OR e.reference LIKE ?)';$q='%'.$_GET['q'].'%';array_push($params,$q,$q,$q);}
    if(!empty($_GET['from'])){$conditions[]='date(e.event_at)>=date(?)';$params[]=$_GET['from'];} if(!empty($_GET['to'])){$conditions[]='date(e.event_at)<=date(?)';$params[]=$_GET['to'];}
    $page=max(1,(int)($_GET['page']??1)); $limit=10; $offset=($page-1)*$limit; $where=implode(' AND ',$conditions);
    $c=$app->db->prepare("SELECT COUNT(*) FROM entries e WHERE $where");$c->execute($params);$total=(int)$c->fetchColumn();
    $s=$app->db->prepare("SELECT e.* FROM entries e WHERE $where ORDER BY e.event_at DESC LIMIT $limit OFFSET $offset");$s->execute($params);$cards='';foreach($s as $e)$cards.=entryCard($app,$u,$e,true);if(!$cards)$cards='<div class="empty"><h2>No matching entries</h2><p>Try changing the filters.</p></div>';
    $query=$_GET;unset($query['page']);$pages='';for($i=1;$i<=ceil($total/$limit);$i++)$pages.='<a class="'.($i===$page?'current':'').'" href="?'.h(http_build_query($query+['page'=>$i])).'">'.$i.'</a>';
    $filters='<form class="filters card" method="get"><input name="q" value="'.h($_GET['q']??'').'" placeholder="Search title, text or reference"><select name="status"><option value="">All statuses</option><option value="active"'.selected($_GET['status']??'','active').'>Open / in progress</option><option value="solved"'.selected($_GET['status']??'','solved').'>Resolved / closed</option><option value="info"'.selected($_GET['status']??'','info').'>Informational</option></select>'.filterSelect('priority',['low','normal','high','emergency']).filterSelect('category',['issue','repair','maintenance','improvement','safety','security','other']).filterSelect('area',areas()).'<label>From<input type="date" name="from" value="'.h($_GET['from']??'').'"></label><label>To<input type="date" name="to" value="'.h($_GET['to']??'').'"></label><button>Filter</button><a href="/history">Clear</a></form>';
    $app->render('History','<div class="pagehead"><div><span class="eyebrow">Property diary</span><h1>History</h1><p>'.h($total).' entries match this view.</p></div>'.($u['role']==='admin'?'<a class="button" href="/history/new">+ New entry</a>':'').'</div>'.$filters.'<section class="timeline">'.$cards.'</section><nav class="pagination">'.$pages.'</nav>');
}

function filterSelect(string $name,array $options): string { $out='<select name="'.$name.'"><option value="">All '.h($name).'s</option>';foreach($options as $v)$out.='<option value="'.h($v).'"'.selected($_GET[$name]??'',$v).'>'.h(ucwords(str_replace('_',' ',$v))).'</option>';return $out.'</select>'; }
function areas(): array { return ['kitchen','bathroom','living_room','bedroom','hallway','exterior','whole_property','other']; }

function entryCard(App $app,array $u,array $e,bool $full): string
{
    $statement = $app->db->prepare(
        'SELECT f.*, u.name AS creator FROM followups f JOIN users u ON u.id = f.created_by
         WHERE f.entry_id = ? ORDER BY f.event_at, f.id'
    );
    $statement->execute([$e['id']]);
    $follow = '';
    foreach ($statement as $item) {
        $editLink = '';
        if ($full && $u['role'] === 'admin') {
            $editUrl = '/history/' . (int)$e['id'] . '/followups/' . (int)$item['id'] . '/edit';
            $editLink = ' · <a href="' . h($editUrl) . '">Edit follow-up</a>';
        }
        $follow .= '<div class="followup" id="followup-' . (int)$item['id'] . '"><span>'
            . h(dt($item['event_at'])) . ' · ' . h($item['creator']) . '</span>' . $editLink
            . '<p>' . nl2br(h($item['body'])) . '</p>'
            . ($item['status_change'] ? badge($item['status_change']) : '') . '</div>';
    }
    $m=$app->db->prepare('SELECT * FROM media WHERE entry_id=? ORDER BY sort_order,id');$m->execute([$e['id']]);$media='';foreach($m as $file)$media.=mediaLink('/files/entry/'.$file['id'],$file['original_name']?:$file['title'],$file['mime_type'],$file['external_url']);
    $actions=$u['role']==='admin'&&$full?'<div class="card-actions"><a href="/history/'.$e['id'].'/edit">Edit</a><a href="/history/'.$e['id'].'/followup">Add follow-up</a><form method="post" action="/history/'.$e['id'].'/archive" data-confirm="Archive this entry?">'.csrf_field($app).'<button class="link danger">Archive</button></form></div>':'';
    return '<article class="entry card priority-'.h($e['priority']).'"><div class="entry-head"><div><span class="reference">'.h($e['reference']).'</span><h2>'.h($e['title']).'</h2></div><div class="badges">'.badge($e['priority']).badge($e['status']).($u['role']==='admin'&&$e['visibility']==='private'?badge('private'):'').'</div></div><div class="entry-meta">'.h(dt($e['event_at'])).' · '.h(ucwords(str_replace('_',' ',$e['category']))).' · '.h(ucwords(str_replace('_',' ',$e['area']))).'</div><div class="entry-body">'.nl2br(h($e['body'])).'</div>'.($e['action_text']?'<div class="action-box"><b>Action to take</b><p>'.nl2br(h($e['action_text'])).'</p></div>':'').($media?'<div class="media-list">'.$media.'</div>':'').($follow?'<div class="followups"><h3>Follow-up timeline</h3>'.$follow.'</div>':'').$actions.'</article>';
}

function mediaLink(string $href,string $name,?string $mime,?string $external): string { $url=$external?:$href;$icon=str_starts_with((string)$mime,'image/')?'▧':(str_starts_with((string)$mime,'video/')?'▶':(str_starts_with((string)$mime,'audio/')?'♪':($mime==='application/pdf'?'PDF':'↗')));return '<a class="media" href="'.h($url).'"'.($external?' target="_blank" rel="noopener noreferrer"':'').'><span>'.$icon.'</span>'.h($name).'</a>'; }

function entryForm(App $app,string $method,?int $id=null): void
{
    $u=$app->requireAdmin(); $e=['title'=>'','body'=>'','category'=>'issue','area'=>'other','priority'=>'normal','status'=>'open','action_text'=>'','visibility'=>'public','event_at'=>(new DateTimeImmutable())->format('Y-m-d\TH:i')];
    if($id){$s=$app->db->prepare('SELECT * FROM entries WHERE id=?');$s->execute([$id]);$e=$s->fetch()?:$app->abort(404,'Entry not found.');$e['event_at']=str_replace(' ','T',substr($e['event_at'],0,16));}
    $error=''; if($method==='POST'){$app->verifyCsrf();foreach(array_keys($e) as $k)if(isset($_POST[$k]))$e[$k]=trim((string)$_POST[$k]);
        $validCat=['issue','repair','maintenance','improvement','safety','security','other'];$validPriority=['low','normal','high','emergency'];$validStatus=['open','in_progress','resolved','closed','not_applicable'];
        if($e['title']===''||$e['body']===''||!in_array($e['category'],$validCat,true)||!in_array($e['priority'],$validPriority,true)||!in_array($e['status'],$validStatus,true))$error='Complete all required fields using valid values.';
        else { $app->db->beginTransaction();try{ $resolved=in_array($e['status'],['resolved','closed'],true)?date('Y-m-d H:i:s'):null;
            if($id){$s=$app->db->prepare('UPDATE entries SET title=?,body=?,category=?,area=?,priority=?,status=?,action_text=?,visibility=?,event_at=?,resolved_at=?,updated_at=CURRENT_TIMESTAMP WHERE id=?');$s->execute([$e['title'],$e['body'],$e['category'],$e['area'],$e['priority'],$e['status'],$e['action_text'],$e['visibility'],str_replace('T',' ',$e['event_at']),$resolved,$id]);}
            else{$s=$app->db->prepare('INSERT INTO entries(title,body,category,area,priority,status,action_text,visibility,event_at,resolved_at,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?)');$s->execute([$e['title'],$e['body'],$e['category'],$e['area'],$e['priority'],$e['status'],$e['action_text'],$e['visibility'],str_replace('T',' ',$e['event_at']),$resolved,$u['id']]);$id=(int)$app->db->lastInsertId();$ref='HH-'.date('Y').'-'.str_pad((string)$id,4,'0',STR_PAD_LEFT);$app->db->prepare('UPDATE entries SET reference=? WHERE id=?')->execute([$ref,$id]);}
            saveMedia($app,$u,(int)$id,null);$app->audit((int)$u['id'],$method==='POST'&&isset($_POST['editing'])?'entry_updated':($id?'entry_saved':'entry_created'),'entry',(int)$id,$e['title']);$app->db->commit();$app->flash('success','History entry saved.');$app->redirect('/history');
        }catch(Throwable $x){$app->db->rollBack();$error=$x->getMessage();}}
    }
    $options=fn(array $vals,string $current)=>implode('',array_map(fn($v)=>'<option value="'.h($v).'"'.selected($current,$v).'>'.h(ucwords(str_replace('_',' ',$v))).'</option>',$vals));
    $app->render($id?'Edit entry':'New entry','<div class="pagehead"><div><span class="eyebrow">Administrator</span><h1>'.($id?'Edit history entry':'Record something new').'</h1><p>Document the event now; follow-up actions can be added later.</p></div></div>'.($error?'<div class="flash error">'.h($error).'</div>':'').'<form class="card form-grid" method="post" enctype="multipart/form-data">'.csrf_field($app).($id?'<input type="hidden" name="editing" value="1">':'').'<label class="wide">Title<input name="title" value="'.h($e['title']).'" required maxlength="160"></label><label class="wide">Description<textarea name="body" required rows="6">'.h($e['body']).'</textarea></label><label>Category<select name="category">'.$options(['issue','repair','maintenance','improvement','safety','security','other'],$e['category']).'</select></label><label>Area<select name="area">'.$options(areas(),$e['area']).'</select></label><label>Priority<select name="priority">'.$options(['low','normal','high','emergency'],$e['priority']).'</select></label><label>Status<select name="status">'.$options(['open','in_progress','resolved','closed','not_applicable'],$e['status']).'</select></label><label>Event date and time<input type="datetime-local" name="event_at" value="'.h($e['event_at']).'" required></label><label>Visibility<select name="visibility">'.$options(['public','private'],$e['visibility']).'</select></label><label class="wide">Action to take<textarea name="action_text" rows="3">'.h($e['action_text']).'</textarea></label><label class="wide upload-zone">Photos, PDF, video or audio<input id="media-input" type="file" name="media[]" multiple accept="image/*,video/*,audio/*,application/pdf" capture="environment"><span>Choose files or use your phone camera</span><div id="media-preview"></div></label><label class="wide">External link<input type="url" name="external_url" placeholder="https://…"></label><div class="wide form-actions"><button>Save entry</button><a href="/history">Cancel</a></div></form>');
}

function saveMedia(App $app,array $u,int $entryId,?int $followupId): void
{
    $url=trim($_POST['external_url']??'');if($url!==''&&!valid_web_url($url))throw new RuntimeException('The external link must use http or https.');
    if($url!=='')$app->db->prepare("INSERT INTO media(entry_id,followup_id,kind,title,external_url,created_by) VALUES(?,?, 'link',?,?,?)")->execute([$entryId,$followupId,parse_url($url,PHP_URL_HOST),$url,$u['id']]);
    if(empty($_FILES['media']['name']))return; $f=$_FILES['media'];
    foreach((array)$f['name'] as $i=>$name){if($name==='')continue;$saved=$app->saveUpload(['name'=>$name,'type'=>$f['type'][$i],'tmp_name'=>$f['tmp_name'][$i],'error'=>$f['error'][$i],'size'=>$f['size'][$i]]);$app->db->prepare('INSERT INTO media(entry_id,followup_id,kind,original_name,stored_name,mime_type,size,checksum,sort_order,created_by) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$entryId,$followupId,$saved['kind'],$saved['original_name'],$saved['stored_name'],$saved['mime_type'],$saved['size'],$saved['checksum'],$i,$u['id']]);}
}

function followup(App $app,string $method,int $id): void
{
    $u=$app->requireAdmin();$s=$app->db->prepare('SELECT * FROM entries WHERE id=? AND archived_at IS NULL');$s->execute([$id]);$e=$s->fetch()?:$app->abort(404,'Entry not found.');$error='';
    if($method==='POST'){$app->verifyCsrf();$body=trim($_POST['body']??'');$at=str_replace('T',' ',$_POST['event_at']??'');$status=$_POST['status_change']??'';if($body===''||$at==='')$error='Text and event date are required.';else{$app->db->beginTransaction();try{$app->db->prepare('INSERT INTO followups(entry_id,body,event_at,status_change,created_by) VALUES(?,?,?,?,?)')->execute([$id,$body,$at,$status?:null,$u['id']]);$fid=(int)$app->db->lastInsertId();if($status){$resolved=in_array($status,['resolved','closed'])?date('Y-m-d H:i:s'):null;$app->db->prepare('UPDATE entries SET status=?,resolved_at=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$status,$resolved,$id]);}saveMedia($app,$u,$id,$fid);$app->audit((int)$u['id'],'followup_created','entry',$id,$body);$app->db->commit();$app->flash('success','Follow-up added.');$app->redirect('/history?q='.urlencode($e['reference']));}catch(Throwable $x){$app->db->rollBack();$error=$x->getMessage();}}}
    $app->render('Add follow-up','<div class="pagehead"><div><span class="eyebrow">'.h($e['reference']).'</span><h1>Add follow-up</h1><p>'.h($e['title']).'</p></div></div>'.($error?'<div class="flash error">'.h($error).'</div>':'').'<form class="card form-grid" method="post" enctype="multipart/form-data">'.csrf_field($app).'<label class="wide">What happened?<textarea name="body" rows="6" required></textarea></label><label>Date and time<input type="datetime-local" name="event_at" value="'.date('Y-m-d\TH:i').'" required></label><label>Update status<select name="status_change"><option value="">No change</option><option>open</option><option>in_progress</option><option>resolved</option><option>closed</option></select></label><label class="wide upload-zone">Attachments<input id="media-input" type="file" name="media[]" multiple accept="image/*,video/*,audio/*,application/pdf" capture="environment"><div id="media-preview"></div></label><label class="wide">External link<input type="url" name="external_url"></label><div class="wide form-actions"><button>Add follow-up</button><a href="/history">Cancel</a></div></form>');
}

function editFollowup(App $app, string $method, int $entryId, int $followupId): void
{
    $admin = $app->requireAdmin();
    if ($method !== 'GET' && $method !== 'POST') {
        header('Allow: GET, POST');
        $app->abort(405, 'Method not allowed.');
    }
    $statement = $app->db->prepare(
        'SELECT f.body, f.event_at, e.title, e.reference FROM followups f
         JOIN entries e ON e.id = f.entry_id
         WHERE f.id = ? AND e.id = ? AND e.archived_at IS NULL'
    );
    $statement->execute([$followupId, $entryId]);
    $item = $statement->fetch() ?: $app->abort(404, 'Follow-up not found.');
    $returnUrl = '/history?q=' . urlencode($item['reference']) . '#followup-' . $followupId;
    $body = $item['body'];
    $eventAt = str_replace(' ', 'T', substr($item['event_at'], 0, 16));
    $error = '';

    if ($method === 'POST') {
        $app->verifyCsrf();
        $body = is_string($_POST['body'] ?? null) ? trim($_POST['body']) : '';
        $eventAt = is_string($_POST['event_at'] ?? null) ? $_POST['event_at'] : '';
        $date = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/D', $eventAt)
            ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $eventAt)
            : false;
        if ($body === '' || !$date || $date->format('Y-m-d\TH:i') !== $eventAt) {
            http_response_code(422);
            $error = 'Enter follow-up text and a valid date and time.';
        } else {
            $app->db->beginTransaction();
            try {
                $update = $app->db->prepare(
                    'UPDATE followups SET body = ?, event_at = ?
                     WHERE id = ? AND entry_id = ?
                     AND EXISTS (SELECT 1 FROM entries WHERE id = ? AND archived_at IS NULL)'
                );
                $update->execute([$body, $date->format('Y-m-d H:i'), $followupId, $entryId, $entryId]);
                if ($update->rowCount() !== 1) {
                    $app->db->rollBack();
                    $app->abort(404, 'Follow-up not found.');
                }
                $app->audit((int)$admin['id'], 'followup_updated', 'followup', $followupId);
                $app->db->commit();
            } catch (Throwable $exception) {
                $app->db->rollBack();
                throw $exception;
            }
            $app->flash('success', 'Follow-up updated.');
            $app->redirect($returnUrl);
        }
    }

    $app->render('Edit follow-up',
        '<div class="pagehead"><div><span class="eyebrow">' . h($item['reference'])
        . '</span><h1>Edit follow-up</h1><p>' . h($item['title']) . '</p></div></div>'
        . ($error ? '<div class="flash error" role="alert">' . h($error) . '</div>' : '')
        . '<form class="card form-grid" method="post">' . csrf_field($app)
        . '<label class="wide">What happened?<textarea name="body" rows="6" required>' . h($body) . '</textarea></label>'
        . '<label>Date and time<input type="datetime-local" name="event_at" value="' . h($eventAt) . '" required></label>'
        . '<div class="wide form-actions"><button>Save follow-up</button><a href="' . h($returnUrl) . '">Cancel</a></div></form>'
    );
}

function archiveEntry(App $app,int $id,string $action): void { $u=$app->requireAdmin();$app->verifyCsrf();$value=$action==='archive'?date('Y-m-d H:i:s'):null;$app->db->prepare('UPDATE entries SET archived_at=? WHERE id=?')->execute([$value,$id]);$app->audit((int)$u['id'],'entry_'.$action,'entry',$id);$app->flash('success','Entry '.($action==='archive'?'archived.':'restored.'));$app->redirect('/history'); }

function documents(App $app,string $method): void
{
    $u=$app->requireLogin();$error='';
    if($method==='POST'){$u=$app->requireAdmin();$app->verifyCsrf();$title=trim($_POST['title']??'');$url=trim($_POST['external_url']??'');if($title===''||($url===''&&empty($_FILES['file']['name'])))$error='Add a title and either a file or link.';else try{$data=['kind'=>'link','original_name'=>null,'stored_name'=>null,'mime_type'=>null,'size'=>null,'checksum'=>null];if(!empty($_FILES['file']['name']))$data=$app->saveUpload($_FILES['file']);if($url!==''&&!valid_web_url($url))throw new RuntimeException('The link must use http or https.');$s=$app->db->prepare('INSERT INTO documents(title,description,document_date,kind,external_url,original_name,stored_name,mime_type,size,checksum,visibility,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');$s->execute([$title,trim($_POST['description']??''),$_POST['document_date']?:null,$data['kind'],$url?:null,$data['original_name'],$data['stored_name'],$data['mime_type'],$data['size'],$data['checksum'],$_POST['visibility']==='private'?'private':'public',$u['id']]);$id=(int)$app->db->lastInsertId();$app->audit((int)$u['id'],'document_created','document',$id,$title);$app->flash('success','Document added.');$app->redirect('/documents');}catch(Throwable $x){$error=$x->getMessage();}}
    $cond=['archived_at IS NULL'];$params=[];if($u['role']!=='admin')$cond[]="visibility='public'";if(!empty($_GET['kind'])){$cond[]='kind=?';$params[]=$_GET['kind'];}if(!empty($_GET['q'])){$cond[]='(title LIKE ? OR description LIKE ?)';$params[]='%'.$_GET['q'].'%';$params[]='%'.$_GET['q'].'%';}$s=$app->db->prepare('SELECT * FROM documents WHERE '.implode(' AND ',$cond).' ORDER BY COALESCE(document_date,created_at) DESC');$s->execute($params);$grid='';foreach($s as $d){$link=$d['external_url']?:'/files/document/'.$d['id'];$grid.='<article class="document card"><div class="doc-icon">'.($d['kind']==='image'?'▧':($d['kind']==='video'?'▶':($d['kind']==='audio'?'♪':($d['kind']==='application'?'PDF':'↗')))).'</div><div><h2>'.h($d['title']).'</h2><p>'.h($d['description']).'</p><small>'.h($d['document_date']?:substr($d['created_at'],0,10)).' · '.h(ucfirst($d['kind'])).'</small></div><div class="card-actions"><a href="'.h($link).'"'.($d['external_url']?' target="_blank" rel="noopener noreferrer"':'').'>Open</a>'.($u['role']==='admin'?'<form method="post" action="/documents/'.$d['id'].'/archive" data-confirm="Archive this document?">'.csrf_field($app).'<button class="link danger">Archive</button></form>':'').'</div></article>';}$grid=$grid?:'<div class="empty"><h2>No documents</h2><p>Add a file or link to build the property library.</p></div>';
    $form='';if($u['role']==='admin')$form='<details class="card add-panel"'.($error?' open':'').'><summary>+ Add document</summary>'.($error?'<div class="flash error">'.h($error).'</div>':'').'<form class="form-grid" method="post" enctype="multipart/form-data">'.csrf_field($app).'<label>Title<input name="title" required></label><label>Document date<input type="date" name="document_date"></label><label class="wide">Description<textarea name="description"></textarea></label><label>Visibility<select name="visibility"><option>public</option><option>private</option></select></label><label>File<input type="file" name="file" accept="image/*,video/*,audio/*,application/pdf"></label><label class="wide">Or external link<input type="url" name="external_url" placeholder="https://…"></label><button>Add document</button></form></details>';
    $app->render('Documents','<div class="pagehead"><div><span class="eyebrow">Property files</span><h1>Documents</h1><p>Receipts, manuals, photos, recordings and useful links.</p></div><button id="view-toggle" class="secondary">Grid / list</button></div>'.$form.'<form class="filters card"><input name="q" value="'.h($_GET['q']??'').'" placeholder="Search documents"><select name="kind"><option value="">All types</option><option value="image"'.selected($_GET['kind']??'','image').'>Images</option><option value="video"'.selected($_GET['kind']??'','video').'>Video</option><option value="audio"'.selected($_GET['kind']??'','audio').'>Audio</option><option value="application"'.selected($_GET['kind']??'','application').'>PDF</option><option value="link"'.selected($_GET['kind']??'','link').'>Links</option></select><button>Filter</button></form><section id="document-grid" class="documents">'.$grid.'</section>');
}

function archiveDocument(App $app,int $id): void { $u=$app->requireAdmin();$app->verifyCsrf();$app->db->prepare('UPDATE documents SET archived_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$id]);$app->audit((int)$u['id'],'document_archived','document',$id);$app->flash('success','Document archived.');$app->redirect('/documents'); }

function fileDownload(App $app,string $type,int $id): void
{
    $u=$app->requireLogin();
    if($type==='entry'){$s=$app->db->prepare('SELECT m.*,e.visibility entry_visibility,e.archived_at FROM media m JOIN entries e ON e.id=m.entry_id WHERE m.id=?');}
    else{$s=$app->db->prepare('SELECT d.*,d.visibility entry_visibility FROM documents d WHERE d.id=? AND d.archived_at IS NULL');}
    $s->execute([$id]);$f=$s->fetch()?:$app->abort(404,'File not found.');if($u['role']!=='admin'&&$f['entry_visibility']!=='public')$app->abort(404,'File not found.');if($type==='entry'&&!empty($f['archived_at']))$app->abort(404,'File not found.');$path=$app->root.'/storage/uploads/'.$f['stored_name'];if(!$f['stored_name']||!is_file($path))$app->abort(404,'File not found.');$downloadName=preg_replace('/[^A-Za-z0-9._ -]/','_',basename((string)$f['original_name']))?:'download';header('Content-Type: '.$f['mime_type']);header('Content-Length: '.filesize($path));header('Content-Disposition: inline; filename="'.$downloadName.'"');header('X-Content-Type-Options: nosniff');readfile($path);exit;
}

function exports(App $app): void
{
    $app->requireLogin();$filters='<div class="export-actions"><a class="export-card" href="/exports/history.xml"><b>History XML</b><span>Entries, follow-ups and media metadata</span></a><a class="export-card" href="/exports/documents.xml"><b>Documents XML</b><span>Document library metadata</span></a></div><form class="card form-grid" method="get" action="/exports/history.pdf"><label>Status<select name="status"><option value="">All</option><option value="active">Open / in progress</option><option value="solved">Resolved / closed</option><option value="info">Informational</option></select></label><label>Priority<select name="priority"><option value="">All</option><option>low</option><option>normal</option><option>high</option><option>emergency</option></select></label><label>From<input type="date" name="from"></label><label>To<input type="date" name="to"></label><div class="wide"><button>Download filtered PDF</button></div></form>';
    $app->render('Exports','<div class="pagehead"><div><span class="eyebrow">Back up & report</span><h1>Exports</h1><p>Download portable records of the history you are allowed to see.</p></div></div>'.$filters.'<div class="notice"><b>Backup note:</b> XML contains metadata and authorized file references, not the uploaded file bytes. Back up the SQLite database and private upload directory as well.</div>');
}

function exportConditions(array $u): array
{
    $c=['e.archived_at IS NULL',visibilitySql($u)];$p=[];if(!empty($_GET['priority'])){$c[]='e.priority=?';$p[]=$_GET['priority'];}if(!empty($_GET['status'])){$map=['active'=>"e.status IN ('open','in_progress')",'solved'=>"e.status IN ('resolved','closed')",'info'=>"e.status='not_applicable'"];if(isset($map[$_GET['status']]))$c[]=$map[$_GET['status']];}if(!empty($_GET['from'])){$c[]='date(e.event_at)>=date(?)';$p[]=$_GET['from'];}if(!empty($_GET['to'])){$c[]='date(e.event_at)<=date(?)';$p[]=$_GET['to'];}return [$c,$p];
}

function exportXml(App $app,string $type): void
{
    $u=$app->requireLogin();$xml=new DOMDocument('1.0','UTF-8');$xml->formatOutput=true;$root=$xml->createElement($type==='history'?'home-history':'home-documents');$root->setAttribute('schema-version','1.0');$root->setAttribute('exported-at',(new DateTimeImmutable())->format(DATE_ATOM));$xml->appendChild($root);$p=$app->property();$prop=$root->appendChild($xml->createElement('property'));foreach(['name','address','tenancy_start_date','timezone'] as $k)$prop->appendChild($xml->createElement($k))->appendChild($xml->createTextNode((string)$p[$k]));
    if($type==='history'){[$conds,$params]=exportConditions($u);$s=$app->db->prepare('SELECT e.* FROM entries e WHERE '.implode(' AND ',$conds).' ORDER BY event_at DESC');$s->execute($params);foreach($s as $e){$node=$root->appendChild($xml->createElement('entry'));foreach(['id','reference','title','body','category','area','priority','status','action_text','visibility','event_at','resolved_at'] as $k)$node->appendChild($xml->createElement($k))->appendChild($xml->createTextNode((string)$e[$k]));$fs=$app->db->prepare('SELECT * FROM followups WHERE entry_id=? ORDER BY event_at');$fs->execute([$e['id']]);$fnode=$node->appendChild($xml->createElement('followups'));foreach($fs as $f){$n=$fnode->appendChild($xml->createElement('followup'));foreach(['id','body','event_at','status_change'] as $k)$n->appendChild($xml->createElement($k))->appendChild($xml->createTextNode((string)$f[$k]));}$ms=$app->db->prepare('SELECT * FROM media WHERE entry_id=? ORDER BY sort_order');$ms->execute([$e['id']]);$mn=$node->appendChild($xml->createElement('attachments'));foreach($ms as $m){$n=$mn->appendChild($xml->createElement('attachment'));$n->setAttribute('id',(string)$m['id']);$n->appendChild($xml->createElement('name'))->appendChild($xml->createTextNode((string)($m['original_name']?:$m['title'])));$n->appendChild($xml->createElement('reference'))->appendChild($xml->createTextNode($m['external_url']?:$app->config['url'].'/files/entry/'.$m['id']));}}}
    else{$cond="archived_at IS NULL".($u['role']!=='admin'?" AND visibility='public'":'');foreach($app->db->query("SELECT * FROM documents WHERE $cond ORDER BY created_at DESC") as $d){$n=$root->appendChild($xml->createElement('document'));foreach(['id','title','description','document_date','kind','visibility','mime_type','size','checksum'] as $k)$n->appendChild($xml->createElement($k))->appendChild($xml->createTextNode((string)$d[$k]));$n->appendChild($xml->createElement('reference'))->appendChild($xml->createTextNode($d['external_url']?:$app->config['url'].'/files/document/'.$d['id']));}}
    header('Content-Type: application/xml; charset=UTF-8');header('Content-Disposition: attachment; filename="'.$type.'-'.date('Y-m-d').'.xml"');echo $xml->saveXML();exit;
}

function exportPdf(App $app): void
{
    $u=$app->requireLogin();if(!class_exists('Dompdf\\Dompdf'))$app->abort(503,'PDF support requires Composer dependencies. Run composer install on the server.');[$conds,$params]=exportConditions($u);$s=$app->db->prepare('SELECT e.* FROM entries e WHERE '.implode(' AND ',$conds).' ORDER BY event_at DESC');$s->execute($params);$rows='';foreach($s as $e){$rows.='<section><h2>'.h($e['reference'].' — '.$e['title']).'</h2><p class="meta">'.h(dt($e['event_at']).' · '.$e['category'].' · '.$e['area'].' · '.$e['priority'].' · '.$e['status']).'</p><p>'.nl2br(h($e['body'])).'</p>';if($e['action_text'])$rows.='<p><b>Action:</b> '.nl2br(h($e['action_text'])).'</p>';$f=$app->db->prepare('SELECT * FROM followups WHERE entry_id=? ORDER BY event_at');$f->execute([$e['id']]);foreach($f as $x)$rows.='<div class="follow"><b>'.h(dt($x['event_at'])).'</b> '.nl2br(h($x['body'])).'</div>';$m=$app->db->prepare('SELECT * FROM media WHERE entry_id=?');$m->execute([$e['id']]);$links=[];foreach($m as $x)$links[]='<a href="'.h($x['external_url']?:$app->config['url'].'/files/entry/'.$x['id']).'">'.h($x['original_name']?:$x['title']).'</a>';if($links)$rows.='<p><b>Attachments:</b> '.implode(', ',$links).'</p>';$rows.='</section>';}$p=$app->property();$html='<!doctype html><meta charset="utf-8"><style>@page{margin:55px 45px}body{font:11px DejaVu Sans;color:#18221c}h1{font-size:24px}h2{font-size:15px;margin-bottom:3px}section{border-top:1px solid #ccd5ce;padding:12px 0;page-break-inside:auto}.meta{color:#647169;font-size:9px}.follow{margin:6px 0 6px 15px;padding-left:8px;border-left:2px solid #86a78e}footer{position:fixed;bottom:-30px;font-size:8px;color:#777}</style><h1>'.h($p['name']).' — Property History</h1><p>Generated '.h(dt(date('Y-m-d H:i:s'))).'</p>'.$rows.'<footer>Home History report</footer>';$pdf=new Dompdf\Dompdf();$pdf->loadHtml($html);$pdf->setPaper('A4');$pdf->render();$pdf->stream('home-history-'.date('Y-m-d').'.pdf',['Attachment'=>true]);exit;
}

function settings(App $app,string $method): void
{
    $u=$app->requireAdmin();$p=$app->property();$error='';if($method==='POST'){$app->verifyCsrf();$name=trim($_POST['name']??'');$start=$_POST['tenancy_start_date']??null;$tz=$_POST['timezone']??'';if($name===''||($start&&$start>date('Y-m-d'))||!in_array($tz,DateTimeZone::listIdentifiers(),true))$error='Enter valid settings; the tenancy date cannot be in the future.';else{$app->db->prepare('UPDATE properties SET name=?,address=?,tenancy_start_date=?,timezone=?,updated_at=CURRENT_TIMESTAMP WHERE id=1')->execute([$name,trim($_POST['address']??''),$start?:null,$tz]);$app->audit((int)$u['id'],'settings_updated','property',1);$app->flash('success','Property settings saved.');$app->redirect('/settings');}}
    $app->render('Settings','<div class="pagehead"><div><span class="eyebrow">Administrator</span><h1>Property settings</h1><p>These details control dashboard durations and report dates.</p></div></div>'.($error?'<div class="flash error">'.h($error).'</div>':'').'<form class="card form-grid" method="post">'.csrf_field($app).'<label>Property name<input name="name" value="'.h($p['name']).'" required></label><label>Tenancy start date<input type="date" name="tenancy_start_date" value="'.h($p['tenancy_start_date']).'" max="'.date('Y-m-d').'"></label><label class="wide">Address<textarea name="address">'.h($p['address']).'</textarea></label><label>Timezone<select name="timezone"><option value="Europe/London"'.selected($p['timezone'],'Europe/London').'>Europe/London</option><option value="UTC"'.selected($p['timezone'],'UTC').'>UTC</option><option value="Europe/Paris"'.selected($p['timezone'],'Europe/Paris').'>Europe/Paris</option><option value="America/New_York"'.selected($p['timezone'],'America/New_York').'>America/New_York</option></select></label><div class="wide"><button>Save settings</button></div></form>');
}

function users(App $app,string $method): void
{
    $u=$app->requireAdmin();$error='';if($method==='POST'){$app->verifyCsrf();$name=trim($_POST['name']??'');$email=strtolower(trim($_POST['email']??''));$password=$_POST['password']??'';$role=$_POST['role']==='admin'?'admin':'viewer';if($name===''||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)<12)$error='Enter a name, valid email and password of at least 12 characters.';else try{$app->db->prepare('INSERT INTO users(name,email,password_hash,role) VALUES(?,?,?,?)')->execute([$name,$email,password_hash($password,PASSWORD_DEFAULT),$role]);$id=(int)$app->db->lastInsertId();$app->audit((int)$u['id'],'user_created','user',$id,$email);$app->flash('success','User created.');$app->redirect('/users');}catch(Throwable){$error='That email address is already in use.';}}
    $rows='';foreach($app->db->query('SELECT id,name,email,role,active,created_at FROM users ORDER BY name') as $x)$rows.='<tr><td><b>'.h($x['name']).'</b><br><small>'.h($x['email']).'</small></td><td>'.badge($x['role']).'</td><td>'.($x['active']?'Active':'Disabled').'</td><td><form method="post" action="/users/'.$x['id'].'/toggle">'.csrf_field($app).'<button class="secondary">'.($x['active']?'Disable':'Enable').'</button></form></td></tr>';
    $app->render('Users','<div class="pagehead"><div><span class="eyebrow">Administrator</span><h1>Users</h1><p>Control who can view and manage the property history.</p></div></div>'.($error?'<div class="flash error">'.h($error).'</div>':'').'<details class="card add-panel"><summary>+ Add user</summary><form class="form-grid" method="post">'.csrf_field($app).'<label>Name<input name="name" required></label><label>Email<input type="email" name="email" required></label><label>Role<select name="role"><option value="viewer">Viewer</option><option value="admin">Administrator</option></select></label><label>Temporary password<input type="password" name="password" minlength="12" required></label><button>Create user</button></form></details><div class="table-wrap card"><table><thead><tr><th>User</th><th>Role</th><th>Status</th><th>Action</th></tr></thead><tbody>'.$rows.'</tbody></table></div>');
}

function toggleUser(App $app,int $id): void
{
    $u=$app->requireAdmin();$app->verifyCsrf();$s=$app->db->prepare('SELECT * FROM users WHERE id=?');$s->execute([$id]);$target=$s->fetch()?:$app->abort(404,'User not found.');if($target['active']&&$target['role']==='admin'){if((int)$app->db->query("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1")->fetchColumn()<=1){$app->flash('error','The final active administrator cannot be disabled.');$app->redirect('/users');}}$new=$target['active']?0:1;$app->db->prepare('UPDATE users SET active=?,updated_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$new,$id]);$app->audit((int)$u['id'],$new?'user_enabled':'user_disabled','user',$id,$target['email']);$app->flash('success','User status updated.');$app->redirect('/users');
}

function auditPage(App $app): void
{
    $app->requireAdmin();$rows='';$s=$app->db->query('SELECT a.*,u.name FROM audit_log a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.created_at DESC LIMIT 200');foreach($s as $x)$rows.='<tr><td>'.h(dt($x['created_at'])).'</td><td>'.h($x['name']?:'System').'</td><td>'.h(ucwords(str_replace('_',' ',$x['action']))).'</td><td>'.h(($x['target_type']?:'').' '.($x['target_id']?:'')).'</td><td>'.h($x['summary']).'</td></tr>';$app->render('Audit log','<div class="pagehead"><div><span class="eyebrow">Administrator</span><h1>Audit log</h1><p>The 200 most recent security and content events.</p></div></div><div class="table-wrap card"><table><thead><tr><th>Time</th><th>Actor</th><th>Action</th><th>Target</th><th>Summary</th></tr></thead><tbody>'.$rows.'</tbody></table></div>');
}
