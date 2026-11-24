/* Instance stories: classic feed strip and an accessible, keyboard-driven viewer. */
(() => {
    'use strict';
    if (window.OpenVKStories) return;
    const t = key => tr('stories_' + key);
    const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    async function api(method, args = {}) {
        const body = new URLSearchParams({...args, hash: document.querySelector('meta[name="csrf"]')?.getAttribute('value') || ''});
        const res = await fetch('/method/' + method + '?auth_mechanism=roaming&v=5.131', {method:'POST',credentials:'same-origin',body});
        const data = await res.json();
        if (data.error || data.error_code) throw new Error(data.error?.error_msg || data.error_msg || t('error'));
        if (!res.ok) throw new Error(t('error'));
        return data.response;
    }
    let active = null;
    function modal(title, wide = false) {
        if (active) active.close();
        const previousFocus = document.activeElement;
        const root = document.createElement('div'); root.className = 'ovk-story-overlay';
        root.innerHTML = `<section class="ovk-story-dialog ${wide ? 'ovk-story-wide' : ''}" role="dialog" aria-modal="true" aria-label="${esc(title)}"><header><b>${esc(title)}</b><button type="button" class="ovk-story-close" aria-label="${esc(t('close'))}">×</button></header><div class="ovk-story-body"></div><div class="ovk-story-error" role="alert"></div></section>`;
        document.body.append(root);
        const cleanup = [];
        const oldOverflow = document.body.style.overflow;document.body.style.overflow='hidden';
        const state = {root,body:root.querySelector('.ovk-story-body'),onClose:cleanup,close(){
            if (!root.isConnected) return;
            cleanup.forEach(fn=>fn());root.remove();document.body.style.overflow=oldOverflow;
            document.removeEventListener('keydown',key);active=null;previousFocus?.focus();
        },error(error){root.querySelector('.ovk-story-error').textContent=error?.message||String(error||'');}};
        function key(e) {
            if(e.key==='Escape'){e.preventDefault();state.close();}
            if(e.key==='Tab'){
                const nodes=[...root.querySelectorAll('button,input,textarea,select,summary,a[href],video[controls],audio[controls]')].filter(n=>!n.disabled&&n.getClientRects().length);
                if(!nodes.length)return;
                if(e.shiftKey&&document.activeElement===nodes[0]){e.preventDefault();nodes.at(-1).focus();}
                else if(!e.shiftKey&&document.activeElement===nodes.at(-1)){e.preventDefault();nodes[0].focus();}
            }
        }
        document.addEventListener('keydown',key);root.querySelector('.ovk-story-close').onclick=state.close;
        root.addEventListener('click',e=>{if(e.target===root)state.close();});
        root.querySelector('.ovk-story-close').focus();active=state;return state;
    }
    async function populate(strip) {
        strip.dataset.initialized='1';
        const list=strip.querySelector('.ovk-stories-list'),status=strip.querySelector('.ovk-stories-status');
        list.querySelector('.ovk-story-new').onclick=compose;
        try {
            const data=await api('stories.get',{section:strip.dataset.storySection,count:100});
            if(!strip.isConnected)return;
            list.querySelectorAll('.ovk-story-person').forEach(n=>n.remove());
            const profiles=new Map(data.profiles.map(p=>[p.id,p]));
            for(const group of data.items){
                const p=profiles.get(group.owner_id);if(!p)continue;
                const button=document.createElement('button');button.type='button';button.className='ovk-story-avatar ovk-story-person';
                button.title=`${p.first_name} ${p.last_name} (${group.stories.length})`;
                const n=group.stories.length,gap=n>1?Math.min(5,100/n/6):0;
                const colors=group.stories.map((s,i)=>`${s.seen?'#a7b4c2':'#5079a2'} ${i*100/n}% ${((i+1)*100/n)-gap}%, transparent ${((i+1)*100/n)-gap}% ${(i+1)*100/n}%`).join(',');
                button.innerHTML=`<span class="ovk-story-ring" style="background:conic-gradient(${colors})"><img src="${esc(p.photo_100)}" alt=""/><small>${n>1?n:''}</small></span><span>${esc(p.first_name)}</span>`;
                button.onclick=()=>view(data.items,profiles,group.owner_id);list.append(button);
            }
            status.textContent=data.items.length?'':t('empty');
        } catch(error){status.textContent=error.message;}
    }
    function refresh(){document.querySelectorAll('.ovk-stories').forEach(populate);}
    function compose(){
        const m=modal(t('new'));
        m.body.innerHTML=`<form class="ovk-story-compose"><p>${esc(t('upload_help'))}</p><label>${esc(t('media'))}<input name="media" type="file" accept="image/jpeg,image/png,image/webp,video/mp4,video/quicktime,video/webm,video/x-matroska" required/></label><div class="ovk-story-upload-preview"></div><label>${esc(t('caption'))}<textarea name="caption" maxlength="1000" rows="2"></textarea></label><fieldset><legend>${esc(t('music'))}</legend><input name="search" type="search" placeholder="${esc(t('search_music'))}"/><select name="audio"><option value="0">${esc(t('no_music'))}</option></select><audio controls preload="none" hidden></audio><label>${esc(t('music_start'))}<input name="start" type="number" min="0" max="36000" value="0"/></label></fieldset><label>${esc(t('privacy'))}<select name="privacy"><option value="all">${esc(t('everyone'))}</option><option value="followers">${esc(t('followers'))}</option><option value="friends">${esc(t('friends'))}</option><option value="only_me">${esc(t('only_me'))}</option></select></label><label><input type="checkbox" name="comments" checked/> ${esc(t('allow_comments'))}</label><label><input type="checkbox" name="share" checked/> ${esc(t('allow_share'))}</label><progress max="100" value="0" hidden></progress><p class="ovk-story-upload-status" role="status"></p><button class="button" type="submit">${esc(t('publish'))}</button></form>`;
        const f=m.body.querySelector('form'),file=f.elements.media,audio=f.querySelector('audio'),preview=f.querySelector('.ovk-story-upload-preview');
        let url=null,searchTimer,xhr,alive=true,mediaDuration=0;const tracks=new Map();
        m.onClose.push(()=>{alive=false;clearTimeout(searchTimer);xhr?.abort();audio.pause();if(url)URL.revokeObjectURL(url);});
        file.onchange=()=>{
            if(url)URL.revokeObjectURL(url);preview.replaceChildren();mediaDuration=0;
            const item=file.files[0];if(!item)return;
            url=URL.createObjectURL(item);const node=document.createElement(item.type.startsWith('video/')?'video':'img');node.src=url;
            if(node.tagName==='VIDEO'){node.controls=true;node.preload='metadata';node.onloadedmetadata=()=>{mediaDuration=node.duration;};}
            preview.append(node);
        };
        async function search(){
            try{const value=f.elements.search.value,data=await api('stories.searchAudio',{q:value});if(!alive||value!==f.elements.search.value)return;
                const selected=f.elements.audio.value;f.elements.audio.innerHTML=`<option value="0">${esc(t('no_music'))}</option>`;tracks.clear();
                data.items.forEach(a=>{tracks.set(String(a.id),a);const opt=new Option(`${a.artist} — ${a.title}`,a.id);f.elements.audio.add(opt);});
                if(tracks.has(selected))f.elements.audio.value=selected;
            }catch(error){if(alive)m.error(error);}
        }
        f.elements.search.oninput=()=>{clearTimeout(searchTimer);searchTimer=setTimeout(search,350);};search();
        f.elements.audio.onchange=()=>{audio.pause();const a=tracks.get(f.elements.audio.value);audio.hidden=!a;if(a){audio.src=a.url;f.elements.start.max=Math.max(0,a.duration-1);}else audio.removeAttribute('src');};
        f.elements.start.onchange=()=>{if(audio.src)audio.currentTime=Math.max(0,Number(f.elements.start.value)||0);};
        f.onsubmit=async e=>{
            e.preventDefault();const item=file.files[0];if(!item)return;
            if(item.size>50000000){m.error(t('file_too_large'));return;}
            if(mediaDuration>60.5){m.error(t('video_too_long'));return;}
            const submit=f.querySelector('[type=submit]'),progress=f.querySelector('progress'),status=f.querySelector('[role=status]');
            submit.disabled=true;m.error('');audio.pause();preview.querySelector('video')?.pause();progress.hidden=false;status.textContent=t('uploading');
            try{
                const type=item.type.startsWith('video/')?'Video':'Photo';
                const server=await api('stories.get'+type+'UploadServer');if(!alive)return;
                const form=new FormData();form.append('file',item);
                const result=await new Promise((resolve,reject)=>{
                    xhr=new XMLHttpRequest();xhr.open('POST',server.upload_url);xhr.timeout=180000;
                    xhr.upload.onprogress=e=>{if(e.lengthComputable)progress.value=e.loaded/e.total*100;if(e.loaded===e.total)status.textContent=t('processing');};
                    xhr.onload=()=>{try{const data=JSON.parse(xhr.responseText);if(data.error)throw new Error(data.error.error_msg);if(xhr.status!==200)throw new Error(t('error'));resolve(data);}catch(err){reject(err);}};
                    xhr.onerror=xhr.ontimeout=()=>reject(new Error(t('error')));xhr.onabort=()=>reject(new Error(t('cancelled')));xhr.send(form);
                });
                if(!alive)return;status.textContent=t('processing');
                await api('stories.save',{upload_results:result.upload_result||result.response.upload_result,caption:f.elements.caption.value,privacy:f.elements.privacy.value,audio_id:f.elements.audio.value,audio_start:f.elements.start.value,allow_comments:Number(f.elements.comments.checked),allow_share:Number(f.elements.share.checked)});
                if(alive){m.close();refresh();}
            }catch(error){if(alive){m.error(error);submit.disabled=false;status.textContent='';}}
        };
    }
    function view(groups,profiles,startOwner,startId=0){
        const items=groups.flatMap(g=>g.stories);if(!items.length)return;
        let index=items.findIndex(s=>s.owner_id===startOwner&&(startId?s.id===startId:!s.seen));
        if(index<0)index=Math.max(0,items.findIndex(s=>s.owner_id===startOwner));
        const m=modal(t('title'),true);
        m.body.innerHTML=`<div class="ovk-story-viewer"><div class="ovk-story-stage"><div class="ovk-story-progress"></div><div class="ovk-story-media"></div><button class="ovk-story-prev" aria-label="${esc(t('previous'))}">‹</button><button class="ovk-story-next" aria-label="${esc(t('next'))}">›</button><button class="ovk-story-pause" type="button" aria-label="${esc(t('pause'))}"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><g class="ovk-story-pause-shape"><rect x="6" y="4" width="4" height="16" rx="1"/><rect x="14" y="4" width="4" height="16" rx="1"/></g><path class="ovk-story-play-shape" d="M8 4.5a1 1 0 0 1 1.5-.86l11 7a1 1 0 0 1 0 1.72l-11 7A1 1 0 0 1 8 18.5z"/></svg></button><div class="ovk-story-caption"></div></div><aside class="ovk-story-sidebar"><div class="ovk-story-author"></div><div class="ovk-story-actions"></div><button class="ovk-story-comments-toggle">${esc(t('comments'))}</button><div class="ovk-story-discussion" hidden><div class="ovk-story-comments"></div><form><textarea maxlength="2000" rows="2" required placeholder="${esc(t('write_comment'))}"></textarea><button class="button">${esc(t('send'))}</button></form></div></aside></div>`;
        const stage=m.body.querySelector('.ovk-story-stage'),media=m.body.querySelector('.ovk-story-media'),discussion=m.body.querySelector('.ovk-story-discussion'),actions=m.body.querySelector('.ovk-story-actions');
        let frame,elapsed=0,last=performance.now(),paused=false,loading=true,closed=false,video=null,revision=0;
        const current=()=>items[index],params=()=>({owner_id:current().owner_id,story_id:current().id});
        function isPaused(){return paused||discussion.hidden===false||!!actions.querySelector('details[open]')||document.hidden||loading;}
        function updatePlaybackIcon(){
            const stopped=paused||!discussion.hidden||!!actions.querySelector('details[open]')||document.hidden;
            const control=stage.querySelector('.ovk-story-pause');
            control.classList.toggle('is-paused',stopped);control.setAttribute('aria-pressed',String(stopped));
        }
        function pauseMedia(){updatePlaybackIcon();if(video){if(isPaused())video.pause();else {const player=video;player.play().catch(()=>{if(video!==player||closed)return;paused=true;loading=false;updatePlaybackIcon();});}}}
        function next(step){if(index+step<0)return;if(index+step>=items.length){m.close();return;}index+=step;show();}
        function key(e){if(/INPUT|TEXTAREA|SELECT/.test(e.target.tagName))return;if(e.key==='ArrowRight'){e.preventDefault();next(1);}else if(e.key==='ArrowLeft'){e.preventDefault();next(-1);}else if(e.code==='Space'){e.preventDefault();togglePause();}}
        function togglePause(){paused=!paused;pauseMedia();}
        document.addEventListener('keydown',key);document.addEventListener('visibilitychange',pauseMedia);
        m.onClose.push(()=>{closed=true;cancelAnimationFrame(frame);video?.pause();document.removeEventListener('keydown',key);document.removeEventListener('visibilitychange',pauseMedia);refresh();});
        stage.querySelector('.ovk-story-prev').onclick=()=>next(-1);stage.querySelector('.ovk-story-next').onclick=()=>next(1);stage.querySelector('.ovk-story-pause').onclick=togglePause;
        let touchX=0;stage.addEventListener('touchstart',e=>{touchX=e.changedTouches[0].clientX;},{passive:true});stage.addEventListener('touchend',e=>{const delta=e.changedTouches[0].clientX-touchX;if(Math.abs(delta)>55)next(delta<0?1:-1);},{passive:true});
        async function comments(){
            const rev=revision;
            try{const data=await api('stories.getComments',params());if(closed||rev!==revision)return;
                const people=new Map(data.profiles.map(p=>[p.id,p]));const list=discussion.querySelector('.ovk-story-comments');list.replaceChildren();
                for(const c of data.items){const p=people.get(c.from_id),row=document.createElement('div');row.className='ovk-story-comment';row.innerHTML=`<a href="/id${Number(c.from_id)}">${esc(p?`${p.first_name} ${p.last_name}`:`id${c.from_id}`)}</a><p>${esc(c.text)}</p>`;
                    if(c.can_delete){const b=document.createElement('button');b.textContent=t('delete');b.onclick=async()=>{try{await api('stories.deleteComment',{...params(),comment_id:c.id});comments();}catch(err){m.error(err);}};row.append(b);}list.append(row);}
                if(!data.items.length)list.textContent=t('no_comments');
            }catch(error){if(!closed)m.error(error);}
        }
        m.body.querySelector('.ovk-story-comments-toggle').onclick=()=>{discussion.hidden=!discussion.hidden;pauseMedia();if(!discussion.hidden)comments();};
        discussion.querySelector('form').onsubmit=async e=>{
            e.preventDefault();const field=e.target.querySelector('textarea'),button=e.target.querySelector('button');button.disabled=true;
            try{await api('stories.createComment',{...params(),message:field.value});field.value='';comments();}catch(error){m.error(error);}finally{button.disabled=false;}
        };
        function show(){
            revision++;elapsed=0;last=performance.now();loading=true;paused=false;discussion.hidden=true;m.error('');video?.pause();video=null;media.replaceChildren();
            const s=current(),p=profiles.get(s.owner_id);m.body.querySelector('.ovk-story-author').innerHTML=`<a href="/id${Number(s.owner_id)}"><img src="${esc(p?.photo_50)}" alt=""/><b>${esc(p?`${p.first_name} ${p.last_name}`:`id${s.owner_id}`)}</b></a><small>${esc(new Date(s.date*1000).toLocaleString())}</small>`;
            stage.querySelector('.ovk-story-caption').textContent=s.caption||'';
            stage.querySelector('.ovk-story-progress').innerHTML=items.filter(v=>v.owner_id===s.owner_id).map(v=>`<span><i style="width:${items.indexOf(v)<index?100:0}%"></i></span>`).join('');
            const node=document.createElement(s.type==='video'?'video':'img');node.src=s.url;node.alt=s.caption||'';
            if(s.type==='video'){
                video=node;node.playsInline=true;node.preload='auto';node.onloadeddata=()=>{loading=false;pauseMedia();};node.onwaiting=()=>{loading=true;};node.onplaying=()=>{loading=false;};node.onended=()=>next(1);
            }else node.onload=()=>{loading=false;pauseMedia();};
            node.onerror=()=>{loading=false;paused=true;updatePlaybackIcon();m.error(t('unavailable'));};media.append(node);
            actions.replaceChildren();
            function button(label,fn,container=actions){const b=document.createElement('button');b.type='button';b.textContent=label;b.onclick=async()=>{b.disabled=true;try{await fn(b);}catch(error){m.error(error);}finally{b.disabled=false;}};container.append(b);return b;}
            const like=button('',async()=>{const data=await api(s.is_liked?'likes.delete':'likes.add',{type:'story',owner_id:s.owner_id,item_id:s.id});s.is_liked=Number(!s.is_liked);s.likes.count=data.likes;updateLike();});
            like.classList.add('ovk-story-like');like.innerHTML='<span class="heart" aria-hidden="true"></span><span class="likeCnt"></span>';
            function updateLike(){like.querySelector('.likeCnt').textContent=s.likes.count;like.setAttribute('aria-pressed',String(!!s.is_liked));like.setAttribute('aria-label',`${tr('mobile_like')}: ${s.likes.count}`);}
            updateLike();
            function pauseForAction(){paused=true;pauseMedia();}
            if(s.can_share)button(`${t('repost')} ${s.reposts.count}`,async b=>{pauseForAction();const message=prompt(t('repost_message'),'');if(message!==null){const result=await api('stories.repost',{...params(),message});s.reposts.count=result.reposts_count;b.textContent=`${t('repost')} ${s.reposts.count}`;m.error(t('reposted'));}});
            const more=document.createElement('details');more.className='ovk-story-more';more.innerHTML=`<summary aria-label="${esc(t('more'))}" title="${esc(t('more'))}">⋯</summary><div></div>`;more.ontoggle=pauseMedia;actions.append(more);const menu=more.querySelector('div');
            button(t('report'),async()=>{pauseForAction();const reason=prompt(t('reason'),'');if(reason){await api('stories.report',{...params(),reason});more.open=false;m.error(t('reported_ok'));}},menu);
            if(s.can_delete)button(t('delete'),async()=>{pauseForAction();if(confirm(t('delete_confirm'))){await api('stories.delete',params());items.splice(index,1);if(index>=items.length)index=items.length-1;if(index<0)m.close();else show();}},menu);
            const count=document.createElement('small');count.textContent=`${t('views')}: ${s.views}`;actions.append(count);
            updatePlaybackIcon();
            discussion.querySelector('form').hidden=!s.can_comment;api('stories.markSeen',params()).catch(()=>{});s.seen=1;
        }
        function tick(now){
            const delta=Math.min(now-last,200);last=now;
            if(!isPaused()){
                elapsed=video?video.currentTime*1000:elapsed+delta;
                const s=current(),own=items.filter(v=>v.owner_id===s.owner_id),bar=stage.querySelectorAll('.ovk-story-progress i')[own.indexOf(s)];
                if(bar)bar.style.width=Math.min(100,elapsed/(s.duration*1000)*100)+'%';
                if(elapsed>=s.duration*1000)next(1);
            }
            if(!closed)frame=requestAnimationFrame(tick);
        }
        show();frame=requestAnimationFrame(tick);
    }
    async function direct(key){
        try{const data=await api('stories.getById',{stories:key});const profiles=new Map(data.profiles.map(p=>[p.id,p]));view([{stories:data.items}],profiles,data.items[0].owner_id,data.items[0].id);}
        catch(error){const m=modal(t('title'));m.error(error);}
    }
    function init(){
        document.querySelectorAll('.ovk-stories:not([data-initialized])').forEach(populate);
        document.querySelectorAll('[data-open-story]:not([data-initialized])').forEach(b=>{b.dataset.initialized='1';b.onclick=()=>direct(b.dataset.openStory);});
        document.querySelectorAll('.ovk-story-direct:not([data-initialized])').forEach(n=>{n.dataset.initialized='1';direct(n.dataset.storyKey);});
    }
    let initTimer;
    new MutationObserver(()=>{clearTimeout(initTimer);initTimer=setTimeout(init,100);}).observe(document.documentElement,{childList:true,subtree:true});
    window.OpenVKStories={refresh,compose,open:direct};
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);else init();
})();
