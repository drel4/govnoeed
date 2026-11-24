<?php
declare(strict_types=1);
namespace openvk\Web\Services;

use Chandler\Database\DatabaseConnection;
use openvk\Web\Models\Entities\User;
use openvk\Web\Models\Entities\Post;
use openvk\Web\Models\Repositories\Users;
use openvk\Web\Models\Repositories\Audios;
use openvk\VKAPI\Exceptions\APIErrorException;

/** Instance-local stories. All visibility and mutation checks live here. */
final class StoriesService
{
    public const LIFETIME = 86400;
    public const MAX_BYTES = 50000000;
    public \PDO $db;
    private array $owners = [];
    private array $subscriptions = [];
    private array $statistics = [];
    public function __construct(public ?User $viewer = null)
    {
        $this->db = DatabaseConnection::i()->getConnection()->getPdo();
    }
    public function error(string $message, int $code = 100): never { throw new APIErrorException($message, $code); }
    public function query(string $sql, array $args = []): \PDOStatement
    {
        $q = $this->db->prepare($sql); $q->execute($args); return $q;
    }
    public function actor(): User
    {
        if (!$this->viewer || $this->viewer->isDeleted() || $this->viewer->isBanned() || !$this->viewer->isActivated()) $this->error('An active, email-verified account is required', 15);
        return $this->viewer;
    }
    public function owner(int $id): ?User { return $this->owners[$id] ??= (new Users())->get($id); }
    public function canView(array $s, bool $archive = false): bool
    {
        $owner = $this->owner((int)$s['owner_id']);
        if (!$owner || $owner->isDeleted() || $owner->isBanned()) return false;
        $mine = $this->viewer && $this->viewer->getId() == $s['owner_id'];
        if ($s['status'] !== 'active' || ((int)$s['expires_at'] <= time() && !($archive && $mine))) return false;
        if (!$owner->canBeViewedBy($this->viewer)) return false;
        if ($this->viewer && ($owner->isBlacklistedBy($this->viewer) || $this->viewer->isBlacklistedBy($owner))) return false;
        if ($mine) return true;
        return match ($s['privacy']) {
            'only_me' => false,
            'followers' => $this->viewer && $this->follows($this->viewer->getId(), (int)$s['owner_id']),
            'friends' => $this->viewer && $this->follows($this->viewer->getId(), (int)$s['owner_id']) && $this->follows((int)$s['owner_id'], $this->viewer->getId()),
            default => true,
        };
    }
    public function follows(int $follower, int $target): bool
    {
        return $this->subscriptions[$follower.':'.$target] ??= (bool)$this->query('SELECT 1 FROM subscriptions WHERE follower=? AND target=? AND model=? LIMIT 1', [$follower,$target,User::class])->fetchColumn();
    }
    public function story(int $owner, int $id, bool $archive = false): array
    {
        $s = $this->query('SELECT * FROM ovk_stories WHERE id=? AND owner_id=?',[$id,$owner])->fetch(\PDO::FETCH_ASSOC);
        if (!$s || !$this->canView($s,$archive)) $this->error('Story is unavailable, expired, or private',15);
        return $s;
    }
    public function profile(User $u): array
    {
        return ['id'=>$u->getId(),'first_name'=>$u->getFirstName(),'last_name'=>$u->getLastName(),
            'name'=>$u->getCanonicalName(),'screen_name'=>'id'.$u->getId(),'sex'=>$u->isFemale()?1:($u->isNeutral()?0:2),
            'photo_50'=>$u->getAvatarURL('miniscule'),'photo_100'=>$u->getAvatarURL('tiny'),'photo_200'=>$u->getAvatarURL('normal'),
            'can_upload_story'=>1,'is_closed'=>false,'can_access_closed'=>true];
    }
    public function base(): string { return rtrim((CHANDLER_ROOT_CONF['websiteUrl']??null) ?: 'https://govnoeed.ru','/'); }
    public function mediaURL(array $s, string $part = 'media'): string
    {
        $archive=(int)$s['expires_at']<=time() && $this->viewer?->getId()==$s['owner_id'];
        $until = $archive ? time()+3600 : min((int)$s['expires_at'],time()+3600);
        $signature = hash_hmac('sha256',$s['id'].':'.$part.':'.$until.($archive?':archive':''),CHANDLER_ROOT_CONF['security']['secret']);
        return $this->base().'/stories/media/'.$s['id'].'/'.$part.'?until='.$until.'&key='.$signature.($archive?'&archive=1':'');
    }
    public function serialize(array $s): array
    {
        $id = (int)$s['id']; $uid = $this->viewer?->getId() ?? 0;
        if (isset($this->statistics[$id])) {
            [$counts,$liked,$seen]=$this->statistics[$id];
        } else {
        $counts=[];
        foreach (['likes','views','reposts'] as $kind) $counts[$kind]=(int)$this->query("SELECT COUNT(*) FROM ovk_story_$kind WHERE story_id=?",[$id])->fetchColumn();
        $counts['comments']=(int)$this->query('SELECT COUNT(*) FROM ovk_story_comments WHERE story_id=? AND deleted=0',[$id])->fetchColumn();
        $liked=(int)(bool)$this->query('SELECT 1 FROM ovk_story_likes WHERE story_id=? AND user_id=?',[$id,$uid])->fetchColumn();
        $seen=(int)(bool)$this->query('SELECT 1 FROM ovk_story_views WHERE story_id=? AND user_id=?',[$id,$uid])->fetchColumn();
        }
        $url=$this->mediaURL($s); $poster=$this->mediaURL($s,'poster');
        $sizes=[['type'=>'x','url'=>$poster,'width'=>(int)$s['width'],'height'=>(int)$s['height']]];
        $item=['id'=>$id,'owner_id'=>(int)$s['owner_id'],'type'=>$s['type'],'date'=>(int)$s['created_at'],
            'expires_at'=>(int)$s['expires_at'],'is_expired'=>(int)($s['expires_at']<=time()),'seen'=>$seen,
            'views'=>$counts['views'],'is_deleted'=>0,'can_see'=>1,'can_like'=>1,'is_liked'=>$liked,
            'can_share'=>(int)($s['allow_share'] && $s['privacy']==='all'),'can_comment'=>(int)(bool)$s['allow_comments'],
            'can_reply'=>0,'can_hide'=>0,'can_ask'=>0,'can_ask_anonymous'=>0,'is_private'=>(int)($s['privacy']!=='all'),
            'is_one_time'=>0,'is_direct'=>0,'is_owner_pinned'=>0,'is_ads'=>0,'is_promo'=>0,'no_sound'=>(int)($s['type']==='photo'),
            'access_key'=>'','track_code'=>'story'.$s['owner_id'].'_'.$id,'caption'=>$s['caption'],
            'replies'=>['count'=>$counts['comments'],'new'=>0],'questions'=>['count'=>0,'new'=>0],
            'duration'=>(float)$s['duration'],'url'=>$url,'poster'=>$poster,'counts'=>$counts,
            'likes'=>['count'=>$counts['likes'],'user_likes'=>$liked],'comments'=>['count'=>$counts['comments']],
            'reposts'=>['count'=>$counts['reposts']],'privacy'=>$s['privacy'],
            'can_delete'=>(int)($uid==$s['owner_id'] || ($this->viewer?->isAdmin() ?? false)),
            'story_url'=>$this->base().'/story'.$s['owner_id'].'_'.$id];
        if ($s['type']==='photo') $item['photo']=['id'=>$id,'owner_id'=>(int)$s['owner_id'],'sizes'=>$sizes,'width'=>(int)$s['width'],'height'=>(int)$s['height'],'photo_604'=>$url,'photo_1280'=>$url,'text'=>$s['caption'],'date'=>(int)$s['created_at']];
        else $item['video']=['id'=>$id,'owner_id'=>(int)$s['owner_id'],'title'=>$s['caption'],'duration'=>(int)ceil($s['duration']),
            'width'=>(int)$s['width'],'height'=>(int)$s['height'],'image'=>$sizes,'first_frame'=>$sizes,
            'photo_320'=>$poster,'photo_800'=>$poster,'files'=>['mp4_480'=>$url,'mp4_720'=>$url],'views'=>$counts['views'],'can_add'=>0];
        if ($s['audio_id']) {
            $a=(new Audios())->get((int)$s['audio_id']);
            if ($a && !$a->isDeleted() && $a->canBeViewedBy($this->viewer)) $item['audio']=['id'=>$a->getId(),'artist'=>$a->getPerformer(),'title'=>$a->getTitle(),'start'=>(int)$s['audio_start']];
        }
        return $item;
    }
    private function prefetchStatistics(array $stories): void
    {
        $ids=array_values(array_unique(array_column($stories,'id')));
        if(!$ids)return;
        // Count only the selected page, with bounded IN clauses rather than 6 queries/story.
        foreach(array_chunk($ids,500) as $chunk){
            foreach($chunk as $id)$this->statistics[$id]=[['likes'=>0,'views'=>0,'comments'=>0,'reposts'=>0],0,0];
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            foreach(['likes','views','comments','reposts'] as $kind){
                $mine=in_array($kind,['likes','views'],true);$args=$mine?array_merge([$this->viewer?->getId()??0],$chunk):$chunk;
                $rows=$this->query("SELECT story_id,COUNT(*) total".($mine?',MAX(user_id=?) mine':'')." FROM ovk_story_$kind WHERE story_id IN ($marks)".($kind==='comments'?' AND deleted=0':'').' GROUP BY story_id',$args)->fetchAll(\PDO::FETCH_ASSOC);
                foreach($rows as $r){$this->statistics[$r['story_id']][0][$kind]=(int)$r['total'];if($mine)$this->statistics[$r['story_id']][$kind==='likes'?1:2]=(int)$r['mine'];}
            }
        }
    }
    public function feed(string $section='local', int $owner=0, int $count=30, int $offset=0, bool $archive=false): array
    {
        $this->actor(); $count=max(1,min($count,100)); $offset=max(0,min($offset,10000));
        if ($archive) $owner=$this->viewer->getId();
        $where="s.status='active'".($archive ? '' : ' AND s.expires_at>'.time()); $args=[];
        if ($owner) { $where.=' AND s.owner_id=?'; $args[]=$owner; }
        elseif ($section!=='global') {
            $where.=' AND (s.owner_id=? OR EXISTS (SELECT 1 FROM subscriptions sub WHERE sub.follower=? AND sub.target=s.owner_id AND sub.model=?))';
            $args=[$this->viewer->getId(),$this->viewer->getId(),User::class];
        }
        // Page owners, not individual stories, so one owner's sequence is never split.
        $ids=$this->query("SELECT s.owner_id, MAX(s.created_at) latest FROM ovk_stories s WHERE $where GROUP BY s.owner_id ORDER BY latest DESC LIMIT 1000",$args)->fetchAll(\PDO::FETCH_COLUMN);
        $groups=[]; $profiles=[]; $visibleGroups=[];
        foreach ($ids as $oid) {
            if ($section==='global' && $oid!=$this->viewer->getId() && $this->owner((int)$oid)?->HideGlobalFeed()) continue;
            $stories=$this->query("SELECT * FROM ovk_stories WHERE owner_id=? AND status='active'".($archive?'':' AND expires_at>'.time()).' ORDER BY created_at,id LIMIT 100',[$oid])->fetchAll(\PDO::FETCH_ASSOC);
            $visible=array_values(array_filter($stories,fn($s)=>$this->canView($s,$archive)));
            if (!$visible) continue;
            $visibleGroups[(int)$oid]=$visible;
        }
        $total=count($visibleGroups);$visibleGroups=array_slice($visibleGroups,$offset,$count,true);
        $this->prefetchStatistics($visibleGroups?array_merge(...array_values($visibleGroups)):[]);
        foreach($visibleGroups as $oid=>$visible){
            $items=array_map(fn($s)=>$this->serialize($s),$visible);
            $groups[]=['id'=>(int)$oid,'owner_id'=>(int)$oid,'type'=>'stories','stories'=>$items,'count'=>count($items),'has_unseen'=>(int)(bool)array_filter($items,fn($s)=>!$s['seen'])];
            $profiles[(int)$oid]=$this->profile($this->owner((int)$oid));
        }
        return ['count'=>$total,'items'=>$groups,'profiles'=>array_values($profiles),'groups'=>[],
            'has_unseen'=>(int)(bool)array_filter($groups,fn($g)=>$g['has_unseen']),'can_upload'=>1];
    }
    public function uploadServer(string $type): array
    {
        $u=$this->actor();
        if ((int)$this->query('SELECT COUNT(*) FROM ovk_stories WHERE owner_id=? AND created_at>?',[$u->getId(),time()-86400])->fetchColumn()>=100) $this->error('Maximum 100 story uploads per day',9);
        if ((int)$this->query('SELECT COUNT(*) FROM ovk_story_uploads WHERE owner_id=? AND expires_at>?',[$u->getId(),time()])->fetchColumn()>=30) $this->error('Too many pending uploads',9);
        if ((int)$this->query("SELECT COUNT(*) FROM ovk_stories WHERE owner_id=? AND status='active' AND expires_at>?",[$u->getId(),time()])->fetchColumn()>=100) $this->error('Maximum 100 active stories',9);
        $token=bin2hex(random_bytes(32));
        $this->query('INSERT INTO ovk_story_uploads(token_hash,owner_id,type,expires_at) VALUES(?,?,?,?)',[hash('sha256',$token),$u->getId(),$type,time()+900]);
        return ['upload_url'=>$this->base().'/stories/upload?ticket='.$token,'user_id'=>$u->getId(),'max_file_size'=>self::MAX_BYTES,'max_duration'=>60];
    }
    public function saveUpload(string $results, string $caption='', string $privacy='all', int $audio=0, int $audioStart=0, int $allowComments=1, int $allowShare=1): array
    {
        set_time_limit(180);
        $uid=$this->actor()->getId();
        $decoded=json_decode($results,true);
        $results=is_array($decoded)?($decoded['upload_result']??$decoded['response']['upload_result']??(array_is_list($decoded)?implode(',',array_filter($decoded,'is_string')):'')):$results;
        $tokens=array_slice(array_filter(explode(',',$results)),0,10); $items=[];
        if (!$tokens) $this->error('upload_results is required');
        foreach ($tokens as $token) {
            $hash=hash('sha256',$token);
            $lock='ovkstory:'.substr($hash,0,48);
            if (!$this->query('SELECT GET_LOCK(?,2)',[$lock])->fetchColumn()) $this->error('This upload is being saved. Please retry.',9);
            try {
            $ticket=$this->query('SELECT * FROM ovk_story_uploads WHERE token_hash=? AND owner_id=? AND expires_at>?',[$hash,$uid,time()])->fetch(\PDO::FETCH_ASSOC);
            if (!$ticket || !$ticket['story_id']) $this->error('Invalid or expired upload result');
            $s=$this->query('SELECT * FROM ovk_stories WHERE id=?',[$ticket['story_id']])->fetch(\PDO::FETCH_ASSOC);
            if ($s['status']==='active') { $items[]=$this->serialize($s); continue; }
            if ($s['status']!=='uploaded') $this->error('Upload is unavailable');
            if (mb_strlen($caption)>1000 || !in_array($privacy,['all','followers','friends','only_me'],true)) $this->error('Invalid caption or privacy');
            if ($audio) $s=$this->overlayAudio($s,$audio,$audioStart);
            $this->query("UPDATE ovk_stories SET status='active',caption=?,privacy=?,allow_comments=?,allow_share=?,created_at=?,expires_at=? WHERE id=? AND status='uploaded'",[$caption,$privacy,(int)(bool)$allowComments,(int)(bool)$allowShare,time(),time()+self::LIFETIME,$s['id']]);
            $s=$this->query('SELECT * FROM ovk_stories WHERE id=?',[$s['id']])->fetch(\PDO::FETCH_ASSOC);
            $items[]=$this->serialize($s);
            } finally { $this->query('SELECT RELEASE_LOCK(?)',[$lock]); }
        }
        return ['count'=>count($items),'items'=>$items];
    }
    public static function directory(): string { return OPENVK_ROOT.'/storage/stories'; }
    public function run(array $command, int $timeout=120): string
    {
        $out=[]; $status=0;
        exec('timeout '.(int)$timeout.' '.implode(' ',array_map('escapeshellarg',$command)).' 2>&1',$out,$status);
        if ($status!==0) { error_log('Story media processing failed, exit '.$status); $this->error('Unable to process media. Please use a standard JPEG/PNG image or MP4 video.',129); }
        return implode("\n",$out);
    }
    public function probe(string $file): array
    {
        $raw=$this->run(['/usr/bin/ffprobe','-v','error','-protocol_whitelist','file,pipe,crypto','-show_streams','-show_format','-of','json',$file],15);
        $data=json_decode($raw,true); if (!$data) $this->error('Invalid media'); return $data;
    }
    public function receive(string $token, array $file): array
    {
        set_time_limit(180);
        $hash=hash('sha256',$token);
        $ticket=$this->query('SELECT * FROM ovk_story_uploads WHERE token_hash=? AND expires_at>?',[$hash,time()])->fetch(\PDO::FETCH_ASSOC);
        if (!$ticket || $ticket['claimed']) $this->error('Upload ticket is invalid or already used',15);
        $owner=$this->owner((int)$ticket['owner_id']); $this->viewer=$owner; $this->actor();
        if (($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']??'') || ($file['size']??0)>self::MAX_BYTES) $this->error('Upload failed or exceeds 50 MB');
        $claimed=$this->query('UPDATE ovk_story_uploads SET claimed=1 WHERE token_hash=? AND claimed=0',[$hash]);
        if ($claimed->rowCount()!==1) $this->error('Upload ticket already used',15);
        $dir=self::directory(); if (!is_dir($dir)) mkdir($dir,0770,true);
        $stem=bin2hex(random_bytes(20)); $input=$dir.'/'.$stem.'.upload';
        if (!move_uploaded_file($file['tmp_name'],$input)) $this->error('Cannot store upload');
        $media=$poster='';
        try {
            $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($input);
            $duration=7.0;
            if ($ticket['type']==='photo') {
                if (!in_array($mime,['image/jpeg','image/png','image/webp'],true)) $this->error('Only JPEG, PNG and WebP photos are supported');
                $size=getimagesize($input);
                if (!$size || $size[0]*$size[1]>24000000) $this->error('Photo resolution must not exceed 24 megapixels');
                $image=imagecreatefromstring(file_get_contents($input));
                if (!$image) $this->error('Invalid image');
                if ($mime==='image/jpeg' && function_exists('exif_read_data')) {
                    $exif=@exif_read_data($input);$orientation=(int)($exif['Orientation']??1);
                    if (in_array($orientation,[2,4,5,7],true)) imageflip($image,IMG_FLIP_HORIZONTAL);
                    $angle=match($orientation){3,4=>180,5,6=>-90,7,8=>90,default=>0};
                    if($angle){$rotated=imagerotate($image,$angle,0);imagedestroy($image);$image=$rotated;}
                }
                $width=imagesx($image);$height=imagesy($image); $factor=min(1,1440/max($width,$height));
                $out=imagescale($image,max(2,(int)($width*$factor)),max(2,(int)($height*$factor)));
                $media=$stem.'.jpg'; imagejpeg($out,$dir.'/'.$media,90);
                $width=imagesx($out);$height=imagesy($out);imagedestroy($out);imagedestroy($image);$poster=$media;
            } else {
                if (!in_array($mime,['video/mp4','video/quicktime','video/webm','video/x-matroska'],true)) $this->error('Unsupported video format');
                $info=$this->probe($input); $duration=(float)($info['format']['duration']??0);
                $video=current(array_filter($info['streams']??[],fn($v)=>($v['codec_type']??'')==='video'));
                if (!$video || $duration<=0 || $duration>60.5 || ($video['width']??0)*($video['height']??0)>24000000) $this->error('Videos must be at most 60 seconds and 24 megapixels');
                $media=$stem.'.mp4';$poster=$stem.'.jpg';
                $this->run(['/usr/bin/ffmpeg','-nostdin','-y','-v','error','-protocol_whitelist','file,pipe,crypto','-i',$input,'-map','0:v:0','-map','0:a:0?','-vf','scale=720:1280:force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1','-c:v','libx264','-preset','veryfast','-crf','24','-pix_fmt','yuv420p','-threads','2','-c:a','aac','-b:a','128k','-t','60','-movflags','+faststart',$dir.'/'.$media]);
                $this->run(['/usr/bin/ffmpeg','-nostdin','-y','-v','error','-i',$dir.'/'.$media,'-frames:v','1',$dir.'/'.$poster],20);
                $size=getimagesize($dir.'/'.$poster);$width=$size[0];$height=$size[1];
            }
            $this->query('INSERT INTO ovk_stories(owner_id,type,media_file,poster_file,width,height,duration,created_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?)',[$owner->getId(),$ticket['type'],$media,$poster,$width,$height,$duration,time(),time()+1800]);
            $id=(int)$this->db->lastInsertId();
            $this->query('UPDATE ovk_story_uploads SET story_id=? WHERE token_hash=?',[$id,$hash]);
            return ['response'=>['upload_result'=>$token,'story_id'=>$id],'upload_result'=>$token];
        } catch (\Throwable $e) {
            foreach (array_unique([$media,$poster]) as $f) if ($f && is_file($dir.'/'.$f)) unlink($dir.'/'.$f);
            throw $e;
        } finally { if (is_file($input)) unlink($input); }
    }
    private function overlayAudio(array $s,int $id,int $start): array
    {
        $a=(new Audios())->get($id);
        if (!$a || $a->isDeleted() || $a->isWithdrawn() || !$a->canBeViewedBy($this->viewer) || !$a->isAvailable()) $this->error('Audio is unavailable',15);
        // Resolve only the local instance's stored original: never fetch user-provided URLs.
        $path=preg_replace('/\.mpd$/','_fragments',$a->getFileName()).'/'.basename((string)parse_url($a->getOriginalURL(true),PHP_URL_PATH));
        if (!is_file($path)) $this->error('The audio original is not ready yet');
        $start=max(0,min($start,max(0,(int)$a->getLength()-1)));
        $dir=self::directory();$out=bin2hex(random_bytes(20)).'.mp4';
        $args=['/usr/bin/ffmpeg','-nostdin','-y','-v','error'];
        if ($s['type']==='photo') array_push($args,'-loop','1','-framerate','25');
        array_push($args,'-i',$dir.'/'.$s['media_file'],'-ss',(string)$start,'-stream_loop','-1','-i',$path,
            '-map','0:v:0','-map','1:a:0','-vf','scale=720:1280:force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1',
            '-c:v','libx264','-preset','veryfast','-crf','24','-pix_fmt','yuv420p','-threads','2','-c:a','aac','-b:a','128k','-t',(string)$s['duration'],'-movflags','+faststart',$dir.'/'.$out);
        try { $this->run($args); } catch (\Throwable $e) { if(is_file($dir.'/'.$out))unlink($dir.'/'.$out);throw $e; }
        $old=$s['media_file'];
        $info=$this->probe($dir.'/'.$out);$video=current(array_filter($info['streams'],fn($v)=>$v['codec_type']==='video'));
        $this->query("UPDATE ovk_stories SET type='video',media_file=?,audio_id=?,audio_start=?,width=?,height=? WHERE id=?",[$out,$id,$start,$video['width'],$video['height'],$s['id']]);
        if ($old!==$s['poster_file'] && is_file($dir.'/'.$old)) unlink($dir.'/'.$old);
        return $this->query('SELECT * FROM ovk_stories WHERE id=?',[$s['id']])->fetch(\PDO::FETCH_ASSOC);
    }
    public function like(int $owner,int $id,bool $add): array
    {
        unset($this->statistics[$id]);
        $u=$this->actor();$this->story($owner,$id);
        if($add)$this->query('INSERT IGNORE INTO ovk_story_likes VALUES(?,?,?)',[$id,$u->getId(),time()]);
        else $this->query('DELETE FROM ovk_story_likes WHERE story_id=? AND user_id=?',[$id,$u->getId()]);
        return ['likes'=>(int)$this->query('SELECT COUNT(*) FROM ovk_story_likes WHERE story_id=?',[$id])->fetchColumn()];
    }
    public function seen(int $owner,int $id): int
    {
        unset($this->statistics[$id]);
        $u=$this->actor();$this->story($owner,$id);
        $this->query('INSERT IGNORE INTO ovk_story_views VALUES(?,?,?)',[$id,$u->getId(),time()]);return 1;
    }
    public function comments(int $owner,int $id,int $offset=0,int $count=50): array
    {
        $this->story($owner,$id);$count=max(1,min(100,$count));$offset=max(0,$offset);
        $rows=$this->query("SELECT * FROM ovk_story_comments WHERE story_id=? AND deleted=0 ORDER BY id LIMIT $count OFFSET $offset",[$id])->fetchAll(\PDO::FETCH_ASSOC);
        $profiles=[];$items=[];
        foreach($rows as $c){$u=$this->owner((int)$c['user_id']);if(!$u||$u->isDeleted())continue;$profiles[$u->getId()]=$this->profile($u);$items[]=['id'=>(int)$c['id'],'from_id'=>$u->getId(),'date'=>(int)$c['created_at'],'text'=>$c['text'],'can_delete'=>(int)($this->viewer && ($this->viewer->getId()==$u->getId()||$this->viewer->getId()==$owner||$this->viewer->isAdmin()))];}
        return ['count'=>(int)$this->query('SELECT COUNT(*) FROM ovk_story_comments WHERE story_id=? AND deleted=0',[$id])->fetchColumn(),'items'=>$items,'profiles'=>array_values($profiles)];
    }
    public function comment(int $owner,int $id,string $text): array
    {
        unset($this->statistics[$id]);
        $u=$this->actor();$s=$this->story($owner,$id);$text=trim($text);
        if(!$s['allow_comments'])$this->error('Comments are disabled',15);
        if(!$text || mb_strlen($text)>2000)$this->error('Comments must contain 1–2000 characters');
        $this->query('INSERT INTO ovk_story_comments(story_id,user_id,text,created_at) VALUES(?,?,?,?)',[$id,$u->getId(),$text,time()]);
        return ['comment_id'=>(int)$this->db->lastInsertId()];
    }
    public function deleteComment(int $owner,int $id,int $comment): int
    {
        unset($this->statistics[$id]);
        $u=$this->actor();$this->story($owner,$id);
        $c=$this->query('SELECT * FROM ovk_story_comments WHERE id=? AND story_id=?',[$comment,$id])->fetch(\PDO::FETCH_ASSOC);
        if(!$c || ($u->getId()!=$c['user_id'] && $u->getId()!=$owner && !$u->isAdmin()))$this->error('Access denied',15);
        $this->query('UPDATE ovk_story_comments SET deleted=1,deleted_by=? WHERE id=?',[$u->getId(),$comment]);return 1;
    }
    public function delete(int $owner,int $id,string $reason=''): int
    {
        $u=$this->actor();
        if($u->getId()!==$owner && !$u->isAdmin())$this->error('Access denied',15);
        $q=$this->query("UPDATE ovk_stories SET status='deleted',deleted_by=?,deletion_reason=? WHERE id=? AND owner_id=?",[$u->getId(),mb_substr($reason,0,500),$id,$owner]);
        if(!$q->rowCount())$this->error('Story not found');
        $this->query('UPDATE ovk_story_reports SET resolved=1 WHERE story_id=?',[$id]);return 1;
    }
    public function repost(int $owner,int $id,string $message=''): array
    {
        unset($this->statistics[$id]);
        $u=$this->actor();$s=$this->story($owner,$id);
        if(!$s['allow_share'] || $s['privacy']!=='all')$this->error('This story cannot be reposted',15);
        $old=$this->query('SELECT post_id FROM ovk_story_reposts WHERE story_id=? AND user_id=?',[$id,$u->getId()])->fetchColumn();
        if($old){$p=(new \openvk\Web\Models\Repositories\Posts())->get((int)$old);return ['success'=>1,'post_id'=>$p?$p->getVirtualId():0,'reposts_count'=>(int)$this->query('SELECT COUNT(*) FROM ovk_story_reposts WHERE story_id=?',[$id])->fetchColumn()];}
        if(mb_strlen($message)>2000)$this->error('Repost message is too long');
        $this->db->beginTransaction();
        try {
            $this->query('INSERT INTO ovk_story_reposts(story_id,user_id,created_at) VALUES(?,?,?)',[$id,$u->getId(),time()]);
            $post=new Post();$post->setOwner($u->getId());$post->setWall($u->getId());
            $post->setContent(trim($message)."\n".$this->base().'/story'.$owner.'_'.$id);$post->save();
            $this->query('UPDATE ovk_story_reposts SET post_id=? WHERE story_id=? AND user_id=?',[$post->getId(),$id,$u->getId()]);
            $this->db->commit();return ['success'=>1,'post_id'=>$post->getVirtualId(),'reposts_count'=>(int)$this->query('SELECT COUNT(*) FROM ovk_story_reposts WHERE story_id=?',[$id])->fetchColumn()];
        } catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function report(int $owner,int $id,string $reason): int
    {
        $u=$this->actor();$this->story($owner,$id);$reason=trim($reason);
        if(!$reason || mb_strlen($reason)>500)$this->error('A reason of 1–500 characters is required');
        $this->query('INSERT INTO ovk_story_reports(story_id,user_id,reason,created_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE reason=VALUES(reason),resolved=0',[$id,$u->getId(),$reason,time()]);return 1;
    }
}
