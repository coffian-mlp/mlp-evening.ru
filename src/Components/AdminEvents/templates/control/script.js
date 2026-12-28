function saveStreamMonitorSettings(event) {
    event.preventDefault();
    const button=event.target.querySelector('button');button.disabled=true;
    fetch('/api.php',{method:'POST',body:new URLSearchParams({action:'save_stream_monitor_settings',csrf_token:window.csrfToken||'',default_streamer:document.getElementById('default-streamer').value})})
        .then(response=>response.json()).then(data=>{
            if(typeof showFlashMessage==='function')showFlashMessage(data.message,data.success?'success':'error');
            else window.alert(data.message);
        }).catch(()=>{if(typeof showFlashMessage==='function')showFlashMessage('Не удалось сохранить стримера.','error');})
        .finally(()=>{button.disabled=false;});
}
