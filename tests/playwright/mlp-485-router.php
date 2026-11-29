<?php
// Serve only the owned synthetic lab; no fixtures or configuration are public.
$root=dirname(__DIR__,2);
if(!is_file($root.'/.mlp485-owned')||!is_file('/.dockerenv'))exit(2);
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(str_contains($path,'..')||preg_match('~^/(?:tests|docs|cache|logs|\.|config\.php|centrifugo_config\.json)~',$path)||
    (str_starts_with($path,'/src/')&&!preg_match('~^/src/Components/[A-Za-z0-9_./-]+\.(?:js|css|png|svg|webp|woff2?)$~D',$path))){http_response_code(404);return true;}
$file=$root.($path==='/'?'/index.php':$path);
if(str_ends_with($file,'.php')&&is_file($file)){require $file;return true;}return false;
