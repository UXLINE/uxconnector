<?php

declare(strict_types=1);

use GlpiPlugin\Uxconnector\Infrastructure\TicketDelta\CloneDatabase;
use GlpiPlugin\Uxconnector\Infrastructure\TicketDelta\DocumentFiles;
use GlpiPlugin\Uxconnector\Infrastructure\TicketDelta\TicketDelta;
use GlpiPlugin\Uxconnector\Infrastructure\TicketDelta\TicketRelations;

// Run with a disposable MariaDB account allowed to create schemas. Never use an existing database.
if (!getenv('UXC_TEST_GLPI_SCHEMA') || !getenv('UXC_TEST_DB_HOST')) {
    fwrite(STDERR, "Set UXC_TEST_GLPI_SCHEMA and UXC_TEST_DB_HOST for the MariaDB integration suite.\n");
    exit(2);
}
spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Uxconnector\\';
    if (str_starts_with($class, $prefix)) {
        require dirname(__DIR__, 2) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    }
});
function expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function blocked(callable $run, string $reason): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        expect(str_contains($error->getMessage(), $reason), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected a failure containing: $reason");
}
function connection(?string $database = null): mysqli
{
    $db = new mysqli(getenv('UXC_TEST_DB_HOST'), getenv('UXC_TEST_DB_USER') ?: 'root',
        getenv('UXC_TEST_DB_PASSWORD') ?: '', $database, (int) (getenv('UXC_TEST_DB_PORT') ?: 3306));
    $db->set_charset('utf8mb4');
    return $db;
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$admin = connection();
$prefix = 'uxc_test_' . bin2hex(random_bytes(6));
$root = sys_get_temp_dir() . '/' . $prefix;
mkdir($root);
try {
    $schema = file_get_contents(getenv('UXC_TEST_GLPI_SCHEMA'));
    foreach (['source', 'target'] as $side) {
        $name = $prefix . '_' . $side;
        $admin->query("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
        $native = connection($name);
        foreach ([...array_keys(TicketRelations::scopes()), 'glpi_users', 'glpi_groups', 'glpi_configs'] as $table) {
            expect((bool) preg_match("/CREATE TABLE `$table` [(].*?;/s", $schema, $match), "Missing schema $table");
            $native->query($match[0]);
        }
        $native->query("INSERT INTO glpi_tickets (id, name, content) VALUES (10,'Original','Détails')");
        $native->query("INSERT INTO glpi_groups (id, name) VALUES (7, 'Service desk')");
        $native->query("INSERT INTO glpi_users (id, name) VALUES (11, 'approver')");
        mkdir($root . '/' . $side);
        $db[$side] = new CloneDatabase($native);
    }
    $src = $db['source'];
    $dst = $db['target'];
    $dst->write(file_get_contents(dirname(__DIR__, 2) . '/sql/install/schema/ticketdeltastates.sql'));
    $files = new DocumentFiles($root . '/source', $root . '/target');
    $job = new TicketDelta($src, $dst, $files);
    blocked(fn () => $job->run('sync'), 'baseline');
    $job->run('initialize');
    blocked(fn () => $job->run('initialize'), 'already initialized');
    $src->write("UPDATE glpi_tickets SET status=2,priority=4 WHERE id=10");
    $src->write("INSERT INTO glpi_tickets (id,name) VALUES (45,'New ticket')");
    $src->write("INSERT INTO glpi_itilfollowups (id,itemtype,items_id,is_private,content) VALUES (90,'Ticket',10,1,'Private')");
    $src->write("INSERT INTO glpi_tickettasks (id,tickets_id,state,actiontime,content) VALUES (91,10,1,450,'Task')");
    $src->write("INSERT INTO glpi_itils_validationsteps (id,itemtype,items_id,minimal_required_validation_percent) VALUES (89,'Ticket',10,100)");
    $src->write("INSERT INTO glpi_ticketvalidations (id,tickets_id,itils_validationsteps_id,itemtype_target,status) VALUES (92,10,89,'User',2)");
    $src->write("INSERT INTO glpi_tickets_users (id,tickets_id,type,alternative_email) VALUES (22,10,1,'demandeur@example.test')");
    $src->write("INSERT INTO glpi_groups_tickets (id,tickets_id,type,groups_id) VALUES (23,10,2,7)");
    $src->write("INSERT INTO glpi_tickets_tickets (id,tickets_id_1,tickets_id_2,link) VALUES (93,10,45,1)");
    $src->write("INSERT INTO glpi_logs (id,itemtype,items_id,new_value) VALUES (100,'Ticket',10,'Requalified')");
    $dst->write("INSERT INTO glpi_logs (id,itemtype,items_id,new_value) VALUES (100,'Config',1,'Local configuration')");
    $src->write("INSERT INTO glpi_itilfollowups (id,itemtype,items_id,content) VALUES (94,'Problem',10,'Out of scope')");
    $bytes = str_repeat("test file\0", 12000);
    $sha = sha1($bytes);
    $path = 'PDF/' . substr($sha, 0, 2) . '/' . substr($sha, 2) . '.PDF';
    $src->write("INSERT INTO glpi_documents (id,name,filename,filepath,sha1sum,tag) VALUES (80,'Report','rapport.pdf',?,?, 'TAG')", [$path, $sha]);
    foreach (['Ticket' => 10, 'ITILFollowup' => 90, 'TicketTask' => 91, 'TicketValidation' => 92] as $type => $parent) {
        $src->write('INSERT INTO glpi_documents_items (documents_id,itemtype,items_id) VALUES (80,?,?)', [$type, $parent]);
    }
    blocked(fn () => $job->run('sync'), 'Source file unavailable');
    expect((int) $dst->scalar('SELECT COUNT(*) FROM glpi_tickets') === 1, 'Partial ticket committed.');
    $file = "$root/source/$path";
    mkdir(dirname($file), 0750, true);
    file_put_contents($file, $bytes);
    $job->run('sync');
    $again = $job->run('sync');
    expect(array_sum($again) === 0, 'Replay modified data.');
    $job->run('verify');
    expect((int) $dst->scalar('SELECT id FROM glpi_tickets WHERE name = ?', ['New ticket']) === 45, 'Ticket number changed.');
    expect((int) $dst->scalar('SELECT COUNT(*) FROM glpi_itilfollowups') === 1, 'Non-ticket followup imported.');
    expect((int) $dst->scalar('SELECT is_private FROM glpi_itilfollowups WHERE id=90') === 1, 'Lost privacy.');
    expect((int) $dst->scalar('SELECT COUNT(*) FROM glpi_documents_items WHERE documents_id=80') === 4, 'Lost attachment relation.');
    expect(file_get_contents("$root/target/$path") === $bytes, 'Attachment bytes differ.');
    expect((int) $dst->scalar('SELECT COUNT(*) FROM glpi_logs') === 2, 'Local history overwritten.');
    $src->write("UPDATE glpi_ticketvalidations SET status=3,users_id_validate=11,comment_validation='Approved',validation_date='2026-03-10 09:14:00' WHERE id=92");
    $src->write("UPDATE glpi_tickettasks SET state=2, users_id_tech=11, begin='2026-03-10 09:15:00', end='2026-03-10 10:00:00' WHERE id=91");
    $src->write("UPDATE glpi_tickets SET solvedate='2026-03-10 10:30:00', status=5, time_to_resolve='2026-03-10 14:15:00', users_id_lastupdater=11 WHERE id=10");
    $src->write("UPDATE glpi_itilfollowups SET content='Edited' WHERE id=90");
    $src->write("DELETE FROM glpi_groups_tickets WHERE id=23");
    $src->write("INSERT INTO glpi_itilsolutions (id,itemtype,items_id,content,status) VALUES (96,'Ticket',10,'Solved',2)");
    $src->write("INSERT INTO glpi_documents_items (documents_id,itemtype,items_id) VALUES (80,'ITILSolution',96)");
    $job->run('sync');
    $job->run('verify');
    expect((int) $dst->scalar('SELECT COUNT(*) FROM glpi_groups_tickets') === 0, 'Removed actor still present.');
    expect((int) $dst->scalar('SELECT status FROM glpi_ticketvalidations WHERE id=92') === 3, 'Late validation missed.');
    expect($dst->scalar('SELECT time_to_resolve FROM glpi_tickets WHERE id=10') === '2026-03-10 14:15:00', 'Lost SLA deadline.');
    expect($dst->scalar('SELECT validation_date FROM glpi_ticketvalidations WHERE id=92') === '2026-03-10 09:14:00', 'Lost response time.');
    $src->write("UPDATE glpi_tickets SET status=2,solvedate=NULL WHERE id=10");
    $job->run('sync');
    expect($dst->scalar('SELECT solvedate FROM glpi_tickets WHERE id=10') === null, 'Reopening not synchronized.');
    $src->write("UPDATE glpi_itilfollowups SET users_id=711 WHERE id=90");
    blocked(fn () => $job->run('sync'), 'Missing target reference');
    $src->write("UPDATE glpi_itilfollowups SET users_id=0 WHERE id=90");
    $dst->write("UPDATE glpi_itilfollowups SET content='Local edit' WHERE id=90");
    $src->write("UPDATE glpi_itilfollowups SET content='Remote edit' WHERE id=90");
    blocked(fn () => $job->run('sync'), 'Target conflict');
    expect($dst->scalar('SELECT content FROM glpi_itilfollowups WHERE id=90') === 'Local edit', 'Local edit overwritten.');
    $dst->write("UPDATE glpi_itilfollowups SET content='Edited' WHERE id=90");
    $job->run('sync');
    $dst->write("INSERT INTO glpi_tickets (id,name) VALUES (46,'Local')");
    $src->write("INSERT INTO glpi_tickets (id,name) VALUES (46,'Remote')");
    blocked(fn () => $job->run('sync'), 'Target conflict');
    expect($dst->scalar('SELECT name FROM glpi_tickets WHERE id=46') === 'Local', 'Ticket collision overwritten.');
    $dst->write('DELETE FROM glpi_tickets WHERE id=46');
    $job->run('sync');
    $job->run('verify');
    $dst->write("INSERT INTO glpi_itilfollowups (id,itemtype,items_id) VALUES (120,'Ticket',45)");
    blocked(fn () => $job->run('verify'), 'Target-only');
    $dst->write("DELETE FROM glpi_itilfollowups WHERE id=120");
    for ($i = 0; $i < 505; $i++) {
        $src->write("INSERT INTO glpi_itilfollowups (id,itemtype,items_id,date_mod) VALUES (?,'Ticket',45,'2026-03-10 12:00:00')", [1000 + $i]);
    }
    $job->run('sync');
    $src->write('DELETE FROM glpi_itilfollowups WHERE id IN (1000,1499,1500)');
    $job->run('sync');
    $job->run('verify');
    expect((int) $dst->scalar('SELECT COUNT(*) FROM glpi_itilfollowups WHERE items_id=45') === 502, 'Keyset paging missed a row.');
    $src->write('UPDATE glpi_tickets SET is_deleted=1 WHERE id=45');
    $job->run('sync');
    expect((int) $dst->scalar('SELECT is_deleted FROM glpi_tickets WHERE id=45') === 1, 'Trash status missed.');
    $src->write('DELETE FROM glpi_tickets WHERE id=46');
    blocked(fn () => $job->run('sync'), 'Source row removed');
    $src->write("INSERT INTO glpi_tickets (id,name) VALUES (46,'Remote')");
    $job->run('sync');
    file_put_contents("$root/target/$path", 'corrupt');
    blocked(fn () => $job->run('verify'), 'checksum mismatch');
    blocked(fn () => $files->transfer(['id'=>99, 'filepath'=>'../config/config_db.php','sha1sum'=>$sha], false), 'storage path');
    echo "PASS: native GLPI schema, ticket ID, child-only deltas, attachments, replay, history, rollback and conflicts.\n";
} finally {
    foreach (['source', 'target'] as $side) {
        $admin->query("DROP DATABASE IF EXISTS `{$prefix}_$side`");
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
