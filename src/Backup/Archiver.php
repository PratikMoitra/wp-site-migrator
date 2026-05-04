<?php
declare(strict_types=1);

namespace SiteMigrator\Backup;

use RuntimeException;
use ZipArchive;

final class Archiver {

    private const MAX_FILE_SIZE = 2147483648; // 2 GB
    private const EXCLUDE = [
        'sm-backups', 'ai1wm-backups', '.git', 'node_modules',
        '.DS_Store', 'Thumbs.db', '.env', 'wp-site-migrator', 'debug.log',
    ];

    public function create(
        string $output_path,
        array $directories,
        ?string $package_file = null,
        ?string $database_file = null
    ): void {
        $zip = new ZipArchive();
        $result = $zip->open( $output_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
        if ( $result !== true ) {
            throw new RuntimeException( "Failed to create ZIP: error {$result}" );
        }
        try {
            if ( $package_file && file_exists( $package_file ) ) {
                $zip->addFile( $package_file, 'package.json' );
            }
            if ( $database_file && file_exists( $database_file ) ) {
                $zip->addFile( $database_file, 'database.sql' );
            }
            foreach ( $directories as $prefix => $source ) {
                if ( is_dir( $source ) ) {
                    $this->add_dir( $zip, $source, $prefix );
                }
            }
        } finally {
            $zip->close();
        }
    }

    public function extract( string $archive, string $dest ): void {
        $zip = new ZipArchive();
        $result = $zip->open( $archive, ZipArchive::RDONLY );
        if ( $result !== true ) {
            throw new RuntimeException( "Failed to open ZIP: error {$result}" );
        }
        try {
            for ( $i = 0; $i < $zip->numFiles; $i++ ) {
                $name = $zip->getNameIndex( $i );
                if ( str_contains( $name, '..' ) || str_starts_with( $name, '/' ) ) {
                    throw new RuntimeException( "Zip-slip attack detected: {$name}" );
                }
            }
            $zip->extractTo( $dest );
        } finally {
            $zip->close();
        }
    }

    private function add_dir( ZipArchive $zip, string $source, string $prefix ): void {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator( $source, \RecursiveDirectoryIterator::SKIP_DOTS ),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ( $it as $item ) {
            $rel = $prefix . DIRECTORY_SEPARATOR . $it->getSubPathname();
            if ( $this->excluded( $item->getPathname(), $rel ) ) continue;
            if ( $item->isDir() ) {
                $zip->addEmptyDir( $rel );
            } elseif ( $item->isFile() && $item->isReadable() && $item->getSize() <= self::MAX_FILE_SIZE ) {
                $zip->addFile( $item->getPathname(), $rel );
            }
        }
    }

    private function excluded( string $abs, string $rel ): bool {
        if ( is_link( $abs ) ) return true;
        $base = basename( $abs );
        foreach ( self::EXCLUDE as $p ) {
            if ( $base === $p || str_contains( $rel, DIRECTORY_SEPARATOR . $p . DIRECTORY_SEPARATOR ) ) {
                return true;
            }
        }
        return false;
    }
}
