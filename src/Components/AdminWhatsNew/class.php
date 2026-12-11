<?php

namespace Components\AdminWhatsNew;

use Core\Component;
use Domain\Auth;
use Domain\WhatsNewManager;

final class AdminWhatsNewComponent extends Component
{
    public function executeComponent()
    {
        Auth::requireAdmin();
        $catalogue = new WhatsNewManager();
        $audience = ($_GET['wn_audience'] ?? '') === 'admin' ? 'admin' : 'viewer';
        $selection = $_GET['wn_entry'] ?? '';
        $this->result = ['audience' => $audience, 'editing' => $selection !== '', 'entry' => null];
        if ($selection === '') {
            $this->result['entries'] = $catalogue->adminEntries($audience);
            $this->result['missing'] = $catalogue->missingDraftCount();
        } elseif ($selection !== 'new') {
            $id = filter_var($selection, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $entry = $id === false ? null : $catalogue->adminEntry($id);
            if (!$entry || $entry['audience'] !== $audience) {
                $this->result['error'] = 'В этом разделе такой справки нет.';
            } else {
                $this->result['entry'] = $entry;
            }
        }
        $this->includeTemplate();
    }
}
