<?php
declare(strict_types=1);
// Run daily as www-data. No public web route; paths always come from our encoder.
require dirname(__DIR__).'/bootstrap.php';
bootstrap_openvk(true);
$service=new \openvk\Web\Services\StoriesService();
$cutoff=time()-30*86400;
$rows=$service->query("SELECT id,media_file,poster_file FROM ovk_stories WHERE expires_at<? OR (status='uploaded' AND created_at<?)",[$cutoff,time()-3600])->fetchAll(PDO::FETCH_ASSOC);
$removed=0;
foreach($rows as $story){
    foreach(array_unique([$story['media_file'],$story['poster_file']]) as $file){
        if(preg_match('/^[a-f0-9]{40}\.(jpg|mp4)$/',$file)&&is_file($service::directory().'/'.$file))unlink($service::directory().'/'.$file);
    }
    $service->db->beginTransaction();
    try{
        foreach(['likes','views','comments','reposts','reports'] as $kind)$service->query("DELETE FROM ovk_story_$kind WHERE story_id=?",[$story['id']]);
        $service->query('DELETE FROM ovk_stories WHERE id=?',[$story['id']]);$service->db->commit();$removed++;
    }catch(Throwable $e){$service->db->rollBack();throw $e;}
}
$service->query('DELETE FROM ovk_story_uploads WHERE expires_at<?',[time()]);
// Sweep encoder outputs abandoned by interrupted requests, but never current media.
$known=array_fill_keys($service->query('SELECT media_file FROM ovk_stories UNION SELECT poster_file FROM ovk_stories')->fetchAll(PDO::FETCH_COLUMN),true);
foreach(glob($service::directory().'/*')?:[] as $path){
    if(!isset($known[basename($path)])&&preg_match('/^[a-f0-9]{40}\.(jpg|mp4|upload)$/',basename($path))&&filemtime($path)<time()-7200)unlink($path);
}
echo 'Removed '.$removed." old stories\n";
