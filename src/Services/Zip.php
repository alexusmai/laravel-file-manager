<?php

namespace Alexusmai\LaravelFileManager\Services;

use Alexusmai\LaravelFileManager\Events\UnzipCreated;
use Alexusmai\LaravelFileManager\Events\UnzipFailed;
use Alexusmai\LaravelFileManager\Events\ZipCreated;
use Alexusmai\LaravelFileManager\Events\ZipFailed;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use ZipArchive;

class Zip
{
    protected $zip;
    protected $request;
    //protected $pathPrefix;

    /**
     * Zip constructor.
     *
     * @param  ZipArchive  $zip
     * @param  Request  $request
     */
    public function __construct(ZipArchive $zip, Request $request)
    {
        $this->zip = $zip;
        $this->request = $request;
        //$this->pathPrefix = Storage::disk($request->input('disk'))->path();
            //->getDriver()
            //->getAdapter()
            //->getPathPrefix();
    }

    /**
     * Create new zip archive
     *
     * @return array
     */
    public function create(): array
    {
        if ($this->createArchive()) {
            return [
                'result' => [
                    'status'  => 'success',
                    'message' => null,
                ],
            ];
        }

        return [
            'result' => [
                'status'  => 'warning',
                'message' => 'zipError',
            ],
        ];
    }

    /**
     * Extract
     *
     * @return array
     */
    public function extract(): array
    {
        if ($this->extractArchive()) {
            return [
                'result' => [
                    'status'  => 'success',
                    'message' => null,
                ],
            ];
        }

        return [
            'result' => [
                'status'  => 'warning',
                'message' => 'zipError',
            ],
        ];
    }

    protected function prefixer($path): string
    {
        return Storage::disk($this->request->input('disk'))->path($path);
    }

    /**
     * Create zip archive
     *
     * @return bool
     */
    protected function createArchive(): bool
    {
        // elements list
        $elements = $this->request->input('elements');

        // Check files for traversal
        if (isset($elements['files']) && is_array($elements['files'])) {
            foreach ($elements['files'] as $file) {
                if (strpos($file, '..') !== false) {
                    event(new ZipFailed($this->request));
                    return false;
                }
            }
        }

        // Check directories for traversal
        if (isset($elements['directories']) && is_array($elements['directories'])) {
            foreach ($elements['directories'] as $directory) {
                if (strpos($directory, '..') !== false) {
                    event(new ZipFailed($this->request));
                    return false;
                }
            }
        }

        // create or overwrite archive
        if ($this->zip->open(
                $this->createName(),
                ZIPARCHIVE::OVERWRITE | ZIPARCHIVE::CREATE
            ) === true
        ) {
            if (isset($elements['files']) && $elements['files']) {
                foreach ($elements['files'] as $file) {
                    $this->zip->addFile(
                        $this->prefixer($file),
                        basename($file)
                    );
                }
            }

            if (isset($elements['directories']) && $elements['directories']) {
                $this->addDirs($elements['directories']);
            }

            $this->zip->close();

            event(new ZipCreated($this->request));

            return true;
        }

        event(new ZipFailed($this->request));

        return false;
    }

    /**
     * Archive extract
     *
     * @return bool
     */
    protected function extractArchive(): bool
    {
        $zipPath = $this->prefixer($this->request->input('path'));
        $rootPath = dirname($zipPath);

        // extract to new folder
        $folder = $this->request->input('folder');

        if ($folder && (strpos($folder, '..') !== false || strpos($folder, '://') !== false)) {
            event(new UnzipFailed($this->request));
            return false;
        }

        $extractPath = $folder ? $rootPath.'/'.$folder : $rootPath;

        if ($this->zip->open($zipPath) === true) {
            // Prevent "Zip Slip": reject archives whose entries would be
            // written outside of the intended extraction directory.
            if (! $this->isSafeArchive($extractPath)) {
                $this->zip->close();

                event(new UnzipFailed($this->request));

                return false;
            }

            $this->zip->extractTo($extractPath);
            $this->zip->close();

            event(new UnzipCreated($this->request));

            return true;
        }

        event(new UnzipFailed($this->request));

        return false;
    }

    /**
     * Make sure every entry of the opened archive stays inside $extractPath
     * after extraction (protection against directory traversal / Zip Slip).
     *
     * @param  string  $extractPath
     *
     * @return bool
     */
    protected function isSafeArchive($extractPath): bool
    {
        $base = rtrim(str_replace('\\', '/', $extractPath), '/').'/';

        for ($i = 0; $i < $this->zip->numFiles; $i++) {
            $entry = $this->zip->getNameIndex($i);

            if ($entry === false) {
                return false;
            }

            $normalized = str_replace('\\', '/', $entry);

            // Absolute paths are never allowed
            if (strpos($normalized, '/') === 0 || preg_match('#^[A-Za-z]:/#', $normalized)) {
                return false;
            }

            // Resolve "." and ".." segments of the destination path
            $segments = [];
            foreach (explode('/', $base.$normalized) as $segment) {
                if ($segment === '' || $segment === '.') {
                    continue;
                }
                if ($segment === '..') {
                    if (empty($segments)) {
                        return false;
                    }
                    array_pop($segments);
                    continue;
                }
                $segments[] = $segment;
            }

            $resolved = '/'.implode('/', $segments).'/';

            // The resolved destination must stay inside the base directory
            if (strpos($resolved, '/'.trim($base, '/').'/') !== 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Add directories - recursive
     *
     * @param  array  $directories
     */
    protected function addDirs(array $directories)
    {
        foreach ($directories as $directory) {

            // Create recursive directory iterator
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->prefixer($directory)),
                RecursiveIteratorIterator::LEAVES_ONLY
            );

            foreach ($files as $name => $file) {
                // Get real and relative path for current item
                $filePath = $file->getRealPath();
                $relativePath = substr(
                    $filePath,
                    strlen($this->fullPath($this->request->input('path')))
                );

                if (!$file->isDir()) {
                    // Add current file to archive
                    $this->zip->addFile($filePath, $relativePath);
                } else {
                    // add empty folders
                    if (!glob($filePath.'/*')) {
                        $this->zip->addEmptyDir($relativePath);
                    }
                }
            }
        }
    }

    /**
     * Create archive name with full path
     *
     * @return string
     */
    protected function createName(): string
    {
        return $this->fullPath($this->request->input('path'))
            .$this->request->input('name');
    }

    /**
     * Generate full path
     *
     * @param $path
     *
     * @return string
     */
    protected function fullPath($path): string
    {
        return $path ? $this->prefixer($path).'/' : $this->prefixer('');
    }
}