<?php

declare(strict_types=1);

namespace WkProjects\WebCore;

/**
 * schema.sql from a database: the tables as "mariadb-dump --no-data --skip-comments" writes them (without
 * AUTO_INCREMENT counters), and the rows of schema_migrations, so a database loaded from schema.sql has no
 * pending migrations. Written by PHP, so it doesn't depend on the version of the client tools: the same
 * database gives the same file in DDEV and in CI.
 */
final class SchemaDump
{
    // mariadb-dump ends its first line with a space; written out, as editors remove trailing spaces (.editorconfig)
    private const string HEADER = "/*M!999999\\- enable the sandbox mode */ \n" . <<<'SQL'

        /*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
        /*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
        /*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
        /*!40101 SET NAMES utf8mb4 */;
        /*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
        /*!40103 SET TIME_ZONE='+00:00' */;
        /*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
        /*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
        /*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
        /*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;

        SQL;

    private const string FOOTER = <<<'SQL'
        /*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

        /*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
        /*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
        /*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
        /*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
        /*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
        /*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
        /*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;


        SQL;

    public static function sql(Database $db): string
    {
        $tables = array_map(
            static fn (array $row): string => (string) array_values($row)[0],
            $db->all("SHOW FULL TABLES WHERE `Table_type` = 'BASE TABLE'"),
        );
        sort($tables, SORT_STRING);   // mariadb-dump's order
        $sql = self::HEADER;
        foreach ($tables as $table) {
            $create = (string) ($db->one('SHOW CREATE TABLE `' . $table . '`')['Create Table'] ?? '');
            $sql .= "DROP TABLE IF EXISTS `{$table}`;\n"
                . "/*!40101 SET @saved_cs_client     = @@character_set_client */;\n"
                . "/*!40101 SET character_set_client = utf8mb4 */;\n"
                // The counter depends on the rows that were ever in the table, not on the schema
                . preg_replace('/ AUTO_INCREMENT=\d+/', '', $create) . ";\n"
                . "/*!40101 SET character_set_client = @saved_cs_client */;\n";
        }
        if (in_array(Migrations::TABLE, $tables, true)) {
            $names = array_column($db->all('SELECT QUOTE(`name`) AS `quoted` FROM `' . Migrations::TABLE . '` ORDER BY `name`'), 'quoted');
            if ($names !== []) {
                $sql .= 'INSERT INTO `' . Migrations::TABLE . "` (`name`) VALUES\n"
                    . implode(",\n", array_map(static fn (mixed $name): string => '(' . $name . ')', $names)) . ";\n";
            }
        }
        return $sql . self::FOOTER;
    }
}
