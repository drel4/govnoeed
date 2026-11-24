<?php
declare(strict_types=1);
namespace openvk\VKAPI\Handlers;

use openvk\Web\Services\StoriesService;

/** VK story flows, plus instance extensions for comments, reports and music. */
final class Stories extends VKAPIRequestHandler
{
    private function service(bool $write=false): StoriesService
    {
        $this->requireUser();
        if ($write) {
            if (($_GET['auth_mechanism']??'')==='roaming' &&
                ($_SERVER['REQUEST_METHOD']!=='POST' || !($GLOBALS['csrfCheck']??false)))
                $this->fail(15,'Invalid CSRF token');
            $this->willExecuteWriteAction();
        }
        return new StoriesService($this->getUser());
    }
    public function get(int $owner_id=0, int $extended=1, string $fields='', int $photo_sizes=1, string $section='local', int $count=30, int $offset=0): object
    { return (object)$this->service()->feed($section,$owner_id,$count,$offset); }
    public function getArchive(int $count=30,int $offset=0): object
    { return (object)$this->service()->feed('local',0,$count,$offset,true); }
    public function getById(string $stories, int $extended=1, string $fields='', int $photo_sizes=1): object
    {
        $svc=$this->service();$items=[];$profiles=[];
        foreach(array_slice(explode(',',$stories),0,100) as $key) {
            if(!preg_match('/^([1-9][0-9]*)_([1-9][0-9]*)(?:_.*)?$/',$key,$m))$svc->error('Invalid story identifier');
            $s=$svc->story((int)$m[1],(int)$m[2]);$items[]=$svc->serialize($s);
            $profiles[(int)$m[1]]=$svc->profile($svc->owner((int)$m[1]));
        }
        return (object)['count'=>count($items),'items'=>$items,'profiles'=>array_values($profiles),'groups'=>[]];
    }
    public function getPhotoUploadServer(int $add_to_news=1,int $user_ids=0,int $group_id=0): object
    { if($group_id)$this->fail(100,'Group stories are not supported');return (object)$this->service(true)->uploadServer('photo'); }
    public function getVideoUploadServer(int $add_to_news=1,int $user_ids=0,int $group_id=0): object
    { if($group_id)$this->fail(100,'Group stories are not supported');return (object)$this->service(true)->uploadServer('video'); }
    public function save(string $upload_results,string $caption='',string $privacy='all',int $audio_id=0,int $audio_start=0,int $allow_comments=1,int $allow_share=1): object
    { return (object)$this->service(true)->saveUpload($upload_results,$caption,$privacy,$audio_id,$audio_start,$allow_comments,$allow_share); }
    public function delete(int $owner_id,int $story_id,string $reason=''): int
    { return $this->service(true)->delete($owner_id,$story_id,$reason); }
    public function markSeen(int $owner_id,int $story_id,string $access_key='',string $source='',string $track_code='',int $progress=100): int
    { return $this->service()->seen($owner_id,$story_id); }
    public function addLike(int $owner_id,int $story_id): object
    { return (object)$this->service(true)->like($owner_id,$story_id,true); }
    public function deleteLike(int $owner_id,int $story_id): object
    { return (object)$this->service(true)->like($owner_id,$story_id,false); }
    public function getViewers(int $owner_id,int $story_id,int $offset=0,int $count=50,int $extended=1,string $fields=''): object
    {
        $s=$this->service();$u=$s->actor();$s->story($owner_id,$story_id,true);
        if($u->getId()!=$owner_id&&!$u->isAdmin())$s->error('Only the author can see viewers',15);
        $count=max(1,min(100,$count));$offset=max(0,$offset);
        $ids=$s->query("SELECT user_id FROM ovk_story_views WHERE story_id=? ORDER BY created_at DESC LIMIT $count OFFSET $offset",[$story_id])->fetchAll(\PDO::FETCH_COLUMN);
        $items=[];foreach($ids as $id){$user=$s->owner((int)$id);if($user&&!$user->isDeleted())$items[]=$extended?$s->profile($user):(int)$id;}
        return (object)['count'=>(int)$s->query('SELECT COUNT(*) FROM ovk_story_views WHERE story_id=?',[$story_id])->fetchColumn(),'items'=>$items];
    }
    public function getComments(int $owner_id,int $story_id,int $offset=0,int $count=50): object
    { return (object)$this->service()->comments($owner_id,$story_id,$offset,$count); }
    public function createComment(int $owner_id,int $story_id,string $message): object
    { return (object)$this->service(true)->comment($owner_id,$story_id,$message); }
    public function deleteComment(int $owner_id,int $story_id,int $comment_id): int
    { return $this->service(true)->deleteComment($owner_id,$story_id,$comment_id); }
    public function repost(int $owner_id,int $story_id,string $message=''): object
    { return (object)$this->service(true)->repost($owner_id,$story_id,$message); }
    public function report(int $owner_id,int $story_id,string $reason): int
    { return $this->service(true)->report($owner_id,$story_id,$reason); }
    public function searchAudio(string $q='',int $count=20): object
    {
        $s=$this->service();$count=max(1,min(30,$count));$items=[];
        $ids=$s->query('SELECT id FROM audios WHERE deleted=0 AND withdrawn=0 AND unlisted=0 AND context_unlisted=0 AND (name LIKE ? OR performer LIKE ?) ORDER BY id DESC LIMIT 100',['%'.mb_substr($q,0,100).'%','%'.mb_substr($q,0,100).'%'])->fetchAll(\PDO::FETCH_COLUMN);
        foreach($ids as $id){$a=(new \openvk\Web\Models\Repositories\Audios())->get((int)$id);if(!$a||!$a->isAvailable()||!$a->canBeViewedBy($this->getUser()))continue;
            $items[]=['id'=>$a->getId(),'artist'=>$a->getPerformer(),'title'=>$a->getTitle(),'duration'=>$a->getLength(),'url'=>$a->getOriginalURL(true)];if(count($items)>=$count)break;}
        return (object)['count'=>count($items),'items'=>$items];
    }
}
