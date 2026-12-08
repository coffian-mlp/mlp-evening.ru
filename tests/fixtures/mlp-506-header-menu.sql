-- Apply after menu_groups_fixture.php in the disposable header lab.
UPDATE menu_items SET show_in_burger = 0
WHERE DATABASE() = 'mlp_phase3' AND parent_id IS NULL AND url = '/episodes.php'
  AND show_in_header = 1;
