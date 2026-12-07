<?php
// Sets the password "admin1234" on the MAIN admin account of every organization.
// Safe: it first saves the old password hashes to storage/app/backups/ so this can be undone.
// Run from the project folder:   php reset-admin-passwords.php
// To undo:                       php reset-admin-passwords.php --undo <path-to-backup-json>

require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

if (($argv[1] ?? '') === '--undo') {
    $rows = json_decode(file_get_contents($argv[2]), true);
    foreach ($rows as $r) {
        DB::table('tbluser')->where('id', $r['id'])->update(['password' => $r['password'], 'plain_password' => $r['plain_password']]);
    }
    echo 'Restored '.count($rows)." accounts to their old passwords.\n";
    exit(0);
}

$rows = DB::select("
    select u.id, u.sub_institute_id as t, u.email, u.password, u.plain_password
    from tbluser u join tbluserprofilemaster p on p.id = u.user_profile_id
    where p.name like '%admin%' and u.status = 1 and u.deleted_at is null
      and u.id = (select min(u2.id) from tbluser u2 join tbluserprofilemaster p2 on p2.id = u2.user_profile_id
                  where u2.sub_institute_id = u.sub_institute_id and p2.name like '%admin%'
                    and u2.status = 1 and u2.deleted_at is null)
    order by u.sub_institute_id");

$dir = __DIR__.'/storage/app/backups';
@mkdir($dir, 0777, true);
$file = $dir.'/tbluser-primary-admin-credentials-'.date('Ymd-His').'.json';
file_put_contents($file, json_encode($rows, JSON_PRETTY_PRINT));
echo "Old passwords saved to: $file\n";

DB::table('tbluser')->whereIn('id', array_map(fn ($r) => $r->id, $rows))
    ->update(['password' => Hash::make('admin1234'), 'plain_password' => null]);

echo "\nThese logins now use the password admin1234:\n";
foreach ($rows as $r) {
    echo "  organization {$r->t}  ->  {$r->email}\n";
}
