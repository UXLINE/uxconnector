<?php

declare(strict_types=1);

namespace GlpiPlugin\Uxconnector\Infrastructure\TicketDelta;

/** Only an administrator of the target host can bind this whole-instance job to a source. */
final class ConfiguredTicketDelta
{
    public static function run(string $mode): array
    {
        if (PHP_SAPI !== 'cli' || !\Plugin::isPluginActive('uxconnector')) {
            throw new \RuntimeException('Run the active UXConnector plugin from the target CLI.');
        }
        $file = GLPI_CONFIG_DIR . '/uxconnector-ticket-delta.json';
        if (!is_readable($file) || (fileperms($file) & 0007) !== 0) {
            throw new \RuntimeException('Provide a private uxconnector-ticket-delta.json in GLPI_CONFIG_DIR.');
        }
        $config = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $target = new CloneDatabase($GLOBALS['DB']);
        $identity = $target->identity();
        if (($config['target_database'] ?? null) !== $identity['db'] || ($config['target_server'] ?? null) !== $identity['host']
            || $GLOBALS['DB']->slave) {
            throw new \RuntimeException('Configured target does not match the current GLPI primary database.');
        }

        $files = new DocumentFiles($config['source_documents'], GLPI_DOC_DIR);
        $db = mysqli_init();
        $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);
        $socket = $config['source_socket'] ?? null;
        $flags = 0;
        $host = 'localhost';
        if ($socket === null) {
            $host = $config['source_host'] ?? '';
            $ca = $config['source_ca'] ?? '';
            if ($host === '' || $host === 'localhost' || !is_readable($ca)) {
                throw new \RuntimeException('A source hostname and trusted CA are required for TCP.');
            }
            $db->ssl_set(null, null, $ca, null, null);
            $db->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, true);
            $flags = MYSQLI_CLIENT_SSL;
        }
        $db->real_connect($host, $config['source_user'], $config['source_password'], $config['source_database'],
            (int) ($config['source_port'] ?? 3306), $socket, $flags);
        try {
            $db->set_charset('utf8mb4');
            $source = new CloneDatabase($db);
            if ($socket === null && empty($source->rows("SHOW SESSION STATUS LIKE 'Ssl_cipher'")[0]['Value'])) {
                throw new \RuntimeException('Source TLS negotiation failed.');
            }
            return (new TicketDelta($source, $target, $files))->run($mode);
        } finally {
            $db->close();
        }
    }

    /** Drivers may include a duplicate key value (email, UUID, etc.) in their messages. */
    public static function failure(\Throwable $error): string
    {
        if ($error instanceof \mysqli_sql_exception) {
            return 'Ticket delta SQL failure, code ' . $error->getCode() . '. Transaction rolled back.';
        }
        return $error instanceof \RuntimeException ? $error->getMessage() : 'Ticket delta failed. Check the configuration.';
    }
}
