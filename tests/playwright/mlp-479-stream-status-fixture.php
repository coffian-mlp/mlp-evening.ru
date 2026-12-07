<?php
/** Isolated template fixture: no database, credentials or network transports. */
namespace Domain {
    final class PublicStreamStatus { public static function current(): array { return ['source'=>'self_hosted','state'=>'unknown','observed_at'=>0,'expires_at'=>0,'revision'=>0,'live_since'=>null]; } }
    final class Auth { public static function generateCsrfToken(): string { return 'fixture'; } }
    final class Privacy { public static function choices(): array { return []; } }
    final class SiteAppearance { public static function assets(): array { return ['theme_luna_background'=>'','theme_celestia_background'=>'','theme_luna_logo'=>'/assets/img/themes/luna-logo.webp','theme_celestia_logo'=>'/assets/img/themes/celestia-logo.webp']; } }
    final class UserManager { public function getUserOptions($id): array { return []; } }
}
namespace {
    require dirname(__DIR__,2).'/autoload.php';
    $root=dirname(__DIR__,2);
    $main=($argv[1]??'main')==='main';
    $_SESSION=($argv[2]??'guest')==='user'?['user_id'=>21,'username'=>'Synthetic479','role'=>'user']:[];
    $_SERVER['REQUEST_URI']=$main?'/':'/schedule.php';
    $app=new class($root) {
        public function __construct(private string $root) {}
        public function assetVersion($path) { return 'fixture'; }
        public function getTitle() { return 'MLP-479 fixture'; }
        public function showHead() { echo '<link rel="stylesheet" href="/src/Components/VideoPlayer/templates/default/style.css">'; }
        public function includeComponent($name,$template='default',$params=[]) {
            $app=$this;
            if($name==='SiteMenu') {
                $item=['id'=>1,'url'=>'/schedule.php','title'=>'Расписание','is_external'=>false,'show_in_burger'=>true,'children'=>[]];
                $arResult=['items'=>[$item],'burger_items'=>[$item],'nav_items'=>[$item],'current_path'=>$_SERVER['REQUEST_URI']];
            } elseif($name==='VideoPlayer') {
                $arResult=['self_hosted'=>true,'hls_url'=>'/live/evening/index.m3u8'];
            } else return;
            require $this->root.'/src/Components/'.$name.'/templates/'.$template.'/template.php';
        }
    };
    $bodyClass=$main?'player-layout':'document-page';$showPageHeader=!$main;
    require $root.'/src/templates/header.php';
    if($main) {
        echo '<div class="player-container"><div class="video-container"><div class="header">';
        $app->includeComponent('SiteMenu','stream');
        echo '<a href="/">';require $root.'/src/templates/site-logo.php';echo '</a>';
        require $root.'/src/templates/theme-switch.php';echo '</div>';
        echo '<div class="video-stage-slot">';$app->includeComponent('VideoPlayer');echo '</div></div><aside style="width:300px">Чат</aside></div>';
    } else echo '<main style="padding:24px"><h1>Расписание</h1></main>';
    echo '<script src="/assets/js/stream-status.js"></script></body></html>';
}
