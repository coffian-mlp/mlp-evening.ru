<?php
namespace Components\AdminAnnouncements;

use Core\Component;
use Domain\Auth;
use Domain\AnnouncementStore;
use Domain\AnnouncementSettings;
use Domain\AnnouncementEvents;
use Infra\ConfigManager;

class AdminAnnouncementsComponent extends Component
{
    public function executeComponent()
    {
        if (!Auth::isAdmin()) {echo 'Access Denied';return;}
        $this->result['config']=ConfigManager::getInstance();
        $store=new AnnouncementStore();
        $this->result['posts']=$store->listing();
        $this->result['events']=[];
        try {
            $events=AnnouncementEvents::upcoming($store,AnnouncementSettings::values(),time());
            $this->result['events']=$events;
            $this->result['upcoming']=reset($events);
        } catch (\InvalidArgumentException $e) {
            $this->result['scheduleError']=$e->getMessage();
        }
        $this->includeTemplate();
    }
}
