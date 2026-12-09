<?php

/**
 *  PHP Mikrotik Billing (https://github.com/hotspotbilling/phpnuxbill/)
 *  by https://t.me/ibnux
 **/

_admin();
// the Settings menu shows Custom Fields to SuperAdmin and Admin only; so does the server
if (!in_array($admin['user_type'], ['SuperAdmin', 'Admin'])) {
    _alert(Lang::T('You do not have permission to access this page'), 'danger', 'dashboard');
}
$ui->assign('_title', Lang::T('Custom Fields'));
$ui->assign('_system_menu', 'settings');

$action = $routes['1'];
$ui->assign('_admin', $admin);

$fieldPath = $UPLOAD_PATH . DIRECTORY_SEPARATOR . "customer_field.json";

switch ($action) {
    case 'save':
        // the fields are what every customer is asked on the registration page: only this site's own form may change them
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Csrf::sameOrigin() || !Csrf::check(_post('csrf_token'))) {
            r2(getUrl('customfield'), 'e', Lang::T('Invalid or Expired CSRF Token') . '.');
        }
        // one posted value of a field row, as plain text (a value posted as an array is ignored)
        $cell = function ($key, $n) {
            $v = $_POST[$key][$n] ?? '';
            return is_string($v) ? trim($v) : '';
        };
        $datas = [];
        $count = isset($_POST['name']) && is_array($_POST['name']) ? count($_POST['name']) : 0;
        for($n=0;$n<$count;$n++){
            if($cell('name', $n) !== ''){
                $type = $cell('type', $n);
                $datas[] = [
                    'order' => (int) $cell('order', $n),
                    'name' => Text::alphanumeric(strtolower(str_replace(" ", "_", $cell('name', $n))), "_"),
                    'type' => in_array($type, ['text', 'date', 'time', 'number', 'option'], true) ? $type : 'text',
                    'placeholder' => $cell('placeholder', $n),
                    'value' => $cell('value', $n),
                    'register' => $cell('register', $n) === '1' ? '1' : '0',
                    'required' => $cell('required', $n) === '1' ? '1' : '0'
                ];
            }
        }
        if(count($datas)>1){
            usort($datas, function ($item1, $item2) {
                return $item1['order'] <=> $item2['order'];
            });
        }
        if(file_put_contents($fieldPath, json_encode($datas))){
            r2(getUrl('customfield'), 's', 'Successfully saved custom fields!');
        }else{
            r2(getUrl('customfield'), 'e', 'Failed to save custom fields!');
        }
    default:
        $fields = [];
        if(file_exists($fieldPath)){
            $fields = json_decode(file_get_contents($fieldPath), true);
        }
        $ui->assign('fields', $fields);
        $ui->display('admin/settings/customfield.tpl');
        break;
}