<?php
declare(strict_types=1);
namespace openvk\Web\Presenters;

use openvk\Web\Services\StoriesService;

final class StoriesPresenter extends OpenVKPresenter
{
    protected $presenterName='stories';
    public function renderUpload(): void
    {
        header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');
        try {
            if($_SERVER['REQUEST_METHOD']!=='POST')throw new \RuntimeException('POST required');
            $file=$_FILES['file']??$_FILES['photo']??$_FILES['video_file']??$_FILES['video']??null;
            if(!$file)throw new \RuntimeException('No file received');
            $service=new StoriesService();
            echo json_encode($service->receive((string)$this->queryParam('ticket'),$file),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        } catch(\Throwable $e) {
            http_response_code(400);
            $known=$e instanceof \openvk\VKAPI\Exceptions\APIErrorException || $e instanceof \RuntimeException;
            if(!$known)error_log('Story upload: '.$e);
            echo json_encode(['error'=>['error_code'=>129,'error_msg'=>$known?$e->getMessage():'Unable to upload story']]);
        }
        exit;
    }
    public function renderMedia(int $id,string $part): void
    {
        $s=new StoriesService($this->user->identity??null);
        $story=$s->query('SELECT * FROM ovk_stories WHERE id=?',[$id])->fetch(\PDO::FETCH_ASSOC);
        $until=(int)$this->queryParam('until');$key=(string)$this->queryParam('key');
        $archive=$this->queryParam('archive')==='1';
        $signature=hash_hmac('sha256',$id.':'.$part.':'.$until.($archive?':archive':''),CHANDLER_ROOT_CONF['security']['secret']);
        // Signed bearer media URLs allow native clients to fetch without a cookie.
        // A signature is issued only after the story's visibility has been checked.
        if(!in_array($part,['media','poster'],true)||!$story||$story['status']!=='active'||($story['expires_at']<=time()&&!$archive)||$story['expires_at']<time()-30*86400||$until<time()||$until>time()+3605||!hash_equals($signature,$key)){$this->notFound();return;}
        $owner=$s->owner((int)$story['owner_id']);
        if(!$owner||$owner->isDeleted()||$owner->isBanned()){$this->notFound();return;}
        $file=$story[$part==='media'?'media_file':'poster_file'];
        if(!preg_match('/^[a-f0-9]{40}\.(jpg|mp4)$/',$file)||!is_file(StoriesService::directory().'/'.$file)){$this->notFound();return;}
        header('Content-Type: '.(str_ends_with($file,'.mp4')?'video/mp4':'image/jpeg'));
        header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');
        header('X-Accel-Redirect: /internal-stories/'.$file);exit;
    }
    public function renderView(int $owner,int $id): void
    {
        $this->assertUserLoggedIn();
        try{(new StoriesService($this->user->identity))->story($owner,$id);}catch(\Throwable $e){$this->notFound();return;}
        $this->template->storyKey=$owner.'_'.$id;
    }
}
