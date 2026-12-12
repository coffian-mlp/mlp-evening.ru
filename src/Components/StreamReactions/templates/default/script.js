(function(){
    'use strict';
    function setupTvMode(stage, button, notice) {
        const enterLabel = button.getAttribute('aria-label');
        const touchPhone = () => matchMedia('(pointer: coarse)').matches && Math.min(screen.width, screen.height) <= 600;
        if (!stage.requestFullscreen && !touchPhone()) {
            button.hidden = true;
            return;
        }

        const homePlayer = stage.closest('.player-container');
        if (homePlayer) {
            button.setAttribute('aria-keyshortcuts', 'F');
            button.title = enterLabel + ' (F)';
            document.addEventListener('keydown', event => {
                if (event.code !== 'KeyF' || event.defaultPrevented || event.repeat || event.isComposing ||
                    event.keyCode === 229 || event.ctrlKey || event.altKey || event.metaKey || event.shiftKey ||
                    event.target.isContentEditable || event.target.closest?.('input, textarea, select, [role="textbox"]') ||
                    !button.isConnected || button.hidden || document.getElementById('global-lightbox')?.getClientRects().length) return;
                event.preventDefault();
                button.click();
            });
        }

        let orientationRequested = false;
        let pagePosition;
        const viewport = window.visualViewport;

        function updateMode() {
            const native = document.fullscreenElement === stage;
            const active = native || stage.classList.contains('tv-pseudo');
            const label = active ? 'Выйти из полноэкранного режима' : enterLabel;
            button.setAttribute('aria-label', label);
            button.title = homePlayer ? label + ' (F)' : label;
            if (native && !orientationRequested && touchPhone() && screen.orientation?.lock) {
                orientationRequested = true;
                try { screen.orientation.lock('landscape').catch(() => {}); } catch { /* API недоступен. */ }
            } else if (!native && orientationRequested) {
                orientationRequested = false;
                try { screen.orientation.unlock?.(); } catch { /* Браузер уже снял блокировку. */ }
            }
            if (active === stage.classList.contains('tv-active')) return;
            stage.classList.toggle('tv-active', active);
            stage.dispatchEvent(new Event('mlp:tv-mode', {bubbles: true}));
        }

        // iOS уменьшает visualViewport при открытии клавиатуры, сохраняя размеры layout viewport.
        function fitViewport() {
            if (!viewport) return;
            stage.style.setProperty('--tv-vw', viewport.width + 'px');
            stage.style.setProperty('--tv-vh', viewport.height + 'px');
            stage.style.setProperty('--tv-x', viewport.offsetLeft + 'px');
            stage.style.setProperty('--tv-y', viewport.offsetTop + 'px');
        }

        function setPseudo(enter) {
            if (enter) {
                pagePosition = [window.scrollX, window.scrollY];
                viewport?.addEventListener('resize', fitViewport);
                viewport?.addEventListener('scroll', fitViewport);
                fitViewport();
            } else {
                viewport?.removeEventListener('resize', fitViewport);
                viewport?.removeEventListener('scroll', fitViewport);
                for (const prop of ['--tv-vw', '--tv-vh', '--tv-x', '--tv-y']) stage.style.removeProperty(prop);
                stage.querySelector('#global-lightbox #lightbox-close')?.click();
            }
            stage.classList.toggle('tv-pseudo', enter);
            document.documentElement.classList.toggle('tv-page-lock', enter);
            updateMode();
            if (!enter) {
                button.focus({preventScroll: true});
                window.scrollTo(...pagePosition);
            }
        }

        stage.exitTvMode = async () => {
            if (stage.classList.contains('tv-pseudo')) setPseudo(false);
            else if (document.fullscreenElement === stage) await document.exitFullscreen();
        };
        button.onclick = async () => {
            try {
                if (stage.classList.contains('tv-active')) await stage.exitTvMode();
                else if (stage.requestFullscreen) await stage.requestFullscreen();
                else setPseudo(true);
            } catch { notice('Полноэкранный режим сейчас недоступен.'); }
        };
        document.addEventListener('fullscreenchange', updateMode);
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && stage.classList.contains('tv-pseudo')) {
                event.preventDefault();
                setPseudo(false);
            }
        });
        window.addEventListener('pagehide', () => {
            if (stage.classList.contains('tv-pseudo')) setPseudo(false);
        });
    }
    function start(){
        document.querySelectorAll('[data-stream-reactions]').forEach(function(tools){
            if(tools._emotionsReady)return;tools._emotionsReady=true;
            var stage=tools.closest('.video-stage');
            var overlay=stage&&stage.querySelector('.stream-emotions'),panel=tools.querySelector('.stream-reaction-panel'),toggle=tools.querySelector('.stream-reaction-toggle'),checkbox=tools.querySelector('.stream-emotions-enabled');
            var buttons=Array.from(tools.querySelectorAll('[data-stream-reaction]')),hint=tools.querySelector('.stream-reaction-hint');
            var catalog={};buttons.forEach(function(button){catalog[button.dataset.streamReaction]=button.textContent;});
            var key='mlp.stream-emotions',seen=new Map(),cooldown=0,pending=false;
            try{if(checkbox)checkbox.checked=localStorage.getItem(key)!=='off';}catch(error){}
            function clear(){if(overlay)overlay.replaceChildren();}
            function positionParticle(particle){
                var flight=particle._streamFlight;if(!flight)return;
                var width=overlay.clientWidth,height=overlay.clientHeight,size=particle.offsetWidth,margin=12;
                var left=margin+flight.start*Math.max(0,width/3-size-margin*2);
                var end=Math.max(left,Math.min(width-size-margin,width*flight.end-size/2));
                var bottom=Math.min(Math.max(60,height*(particle.classList.contains('reduced-motion')?.28:.12)),Math.max(8,height-size-20));
                var rise=Math.max(0,height-size-bottom-Math.max(12,Math.min(24,height*.04))),bounce=Math.min(36,Math.max(8,height*.055),rise*.25);
                particle.style.left=left+'px';particle.style.bottom=bottom+'px';particle.style.setProperty('--emotion-drift',(end-left)+'px');particle.style.setProperty('--emotion-rise',rise+'px');particle.style.setProperty('--emotion-bounce',bounce+'px');
            }
            function resizeParticles(){if(overlay)overlay.querySelectorAll('.stream-emotion').forEach(positionParticle);}
            var observer=null;if(overlay){if(window.ResizeObserver){observer=new ResizeObserver(resizeParticles);observer.observe(overlay);}else window.addEventListener('resize',resizeParticles);}
            function mediaAllowed(){return tools.dataset.streamReactions==='chat'||!!(stage&&stage.querySelector('[data-self-hosted-url]'))||!!(window.privacyChoices&&window.privacyChoices.external_media);}
            function render(event){
                var data=event.detail;if(!data||!catalog[data.reaction]||typeof data.event_id!=='string'||!/^sr-\d{1,20}$/.test(data.event_id)||!Number.isFinite(data.expires_at))return;
                var now=Date.now();seen.forEach(function(expires,id){if(expires<=now)seen.delete(id);});
                if(data.expires_at<=now||data.expires_at>now+15000||seen.has(data.event_id))return;
                seen.set(data.event_id,data.expires_at);if(seen.size>256)seen.delete(seen.keys().next().value);
                if(!checkbox.checked||!mediaAllowed()||document.hidden||overlay.children.length>=12)return;
                var particle=document.createElement('span'),lifetime=5000+Math.round(Math.random()*2000);particle.className='stream-emotion';particle.textContent=catalog[data.reaction];
                particle._streamFlight={start:Math.random(),end:.72+Math.random()*.18};particle.style.animationDuration=lifetime+'ms';
                if(window.matchMedia('(prefers-reduced-motion: reduce)').matches)particle.classList.add('reduced-motion');
                overlay.appendChild(particle);positionParticle(particle);setTimeout(function(){particle.remove();},lifetime+100);
            }
            if(overlay&&checkbox){
                window.addEventListener('mlp:stream-reaction',render);
                checkbox.onchange=function(){try{localStorage.setItem(key,checkbox.checked?'on':'off');}catch(error){}if(!checkbox.checked)clear();};
                window.addEventListener('storage',function(event){if(event.key===key){checkbox.checked=event.newValue!=='off';if(!checkbox.checked)clear();}});
            }
            document.addEventListener('visibilitychange',function(){if(document.hidden)clear();});
            function onEscape(event){
                if(event.key!=='Escape')return;
                var returnFocus=panel.contains(document.activeElement);
                setPanelOpen(false);
                if(returnFocus)toggle.focus();
            }
            function setPanelOpen(open){
                panel.hidden=!open;
                toggle.setAttribute('aria-expanded',String(open));
                if(open)document.addEventListener('keydown',onEscape);
                else document.removeEventListener('keydown',onEscape);
            }
            window.addEventListener('privacychange',function(){if(!mediaAllowed()){clear();setPanelOpen(false);}});
            toggle.onclick=function(){setPanelOpen(panel.hidden);};
            document.addEventListener('click',function(event){if(!panel.hidden&&!tools.contains(event.target))setPanelOpen(false);});
            function notice(text){if(window.showFlashMessage)window.showFlashMessage(text,'error');else hint.textContent=text;}
            function update(){var seconds=Math.max(0,Math.ceil((cooldown-Date.now())/1000));buttons.forEach(function(button){button.disabled=pending||seconds>0;});hint.textContent=seconds?'Следующая эмоция через '+seconds+' с':'Одна эмоция раз в 3 секунды';}
            buttons.forEach(function(button){button.onclick=async function(){
                if(pending||Date.now()<cooldown)return;
                if(!window.currentUserId){notice('Войди, чтобы отправлять эмоции.');return;}
                if(!mediaAllowed()){notice('Разреши загрузку плеера, чтобы отправлять эмоции к эфиру.');return;}
                pending=true;update();
                try{
                    var response=await fetch('/api.php',{method:'POST',body:new URLSearchParams({action:'send_stream_reaction',reaction:button.dataset.streamReaction,csrf_token:window.csrfToken||''})});
                    var out=await response.json();if(!out.success)throw Error(out.message);
                    cooldown=Date.now()+3000;window.dispatchEvent(new CustomEvent('mlp:stream-reaction',{detail:out.data.event}));
                }catch(error){notice(error.message||'Не удалось отправить эмоцию.');}finally{pending=false;update();}
            };});
            var timer=setInterval(update,500);window.addEventListener('pagehide',function(){clearInterval(timer);if(observer)observer.disconnect();clear();});window.addEventListener('pageshow',function(event){if(event.persisted){clearInterval(timer);timer=setInterval(update,500);if(observer)observer.observe(overlay);update();}});update();
            var fullscreen=tools.querySelector('.stream-fullscreen');
            if (fullscreen && stage) setupTvMode(stage, fullscreen, notice);
        });
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start);else start();
})();
