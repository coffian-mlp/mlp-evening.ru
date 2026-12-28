<?php
namespace Components\AdminAnnouncements;

use Core\Component;
use Domain\Auth;
use Domain\AnnouncementStore;
use Domain\AnnouncementSettings;
use Domain\AnnouncementEvents;

class AdminAnnouncementsComponent extends Component
{
    public function executeComponent()
    {
        if (!Auth::isAdmin()) {echo 'Access Denied';return;}
        if ($this->templateName === 'log') {
            $this->includeTemplate();
            return;
        }
        $this->result['settings']=AnnouncementSettings::channelValues(withNumber: false);
        $store=new AnnouncementStore();
        $this->result['posts']=$store->listing();
        $this->result['events']=[];
        try {
            $events=AnnouncementEvents::upcoming($store,$this->result['settings'],time());
            $this->result['events']=$events;
            $this->result['upcoming']=reset($events);
        } catch (\InvalidArgumentException $e) {
            $this->result['scheduleError']=$e->getMessage();
        }
        $this->includeTemplate();
    }
}
