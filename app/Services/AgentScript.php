<?php

namespace App\Services;

/**
 * The server agent as /agent serves it: the file in the repository, with the address of
 * this installation written into its one empty line. That line is the only difference,
 * and the address is checked first, so nothing a visitor sends ends up in the script.
 */
class AgentScript
{
    public const PATH = 'resources/agent/pharos-agent.sh';

    public const PLACEHOLDER = "PHAROS_URL=''";

    /** The address reports go to: the installation URL, where the API answers. */
    public static function baseUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** The line to run on a server for this key. */
    public static function installLine(string $key): string
    {
        return 'curl -fsSL '.self::baseUrl().'/agent | sudo sh -s -- '.$key;
    }

    /** The script to serve, or null when the installation URL cannot be written into it safely. */
    public static function render(): ?string
    {
        $url = self::baseUrl();
        if (preg_match('#^https?://[A-Za-z0-9.:\[\]-]+(?:/[A-Za-z0-9._~/-]*)?$#D', $url) !== 1) {
            return null;
        }
        $script = (string) file_get_contents(base_path(self::PATH));

        return preg_replace('/^'.preg_quote(self::PLACEHOLDER, '/').'$/m', "PHAROS_URL='".$url."'", $script, 1);
    }
}
