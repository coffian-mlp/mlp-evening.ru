function editCommand(cmd) {
    document.getElementById('command-form-title').innerText = '✏️ Редактировать Команду';
    document.getElementById('command-id').value = cmd.id;
    document.getElementById('command_prefix').value = cmd.command_prefix;
    document.getElementById('command_description').value = cmd.description;
    document.getElementById('handler_type').value = cmd.handler_type;
    document.getElementById('system_prompt').value = cmd.system_prompt;
    document.getElementById('command_is_active').checked = cmd.is_active == 1;
    document.getElementById('cancel-edit-btn').style.display = 'block';

    // Плавный скролл к форме
    document.getElementById('command-form-card').scrollIntoView({ behavior: 'smooth' });
}

function resetCommandForm() {
    document.getElementById('command-form-title').innerText = '➕ Добавить Команду';
    document.getElementById('command-id').value = '0';
    document.getElementById('command_prefix').value = '';
    document.getElementById('command_description').value = '';
    document.getElementById('handler_type').value = 'text';
    document.getElementById('system_prompt').value = '';
    document.getElementById('command_is_active').checked = true;
    document.getElementById('cancel-edit-btn').style.display = 'none';
}
