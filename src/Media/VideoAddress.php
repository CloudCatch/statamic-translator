<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Media;

/**
 * A hosted video, read out of whichever address a page used for it.
 *
 * One YouTube video is printed half a dozen ways: the page somebody pasted
 * into the editor, the player an embed block turned that into, the short
 * link in a button, the thumbnail a lazy loader shows until it is clicked.
 * A site owner who says "show this video instead in Spanish" means all of
 * them, and should not have to know that there are several. So a video is
 * identified by who hosts it and what they call it, and the address is put
 * back together around the new id in the shape it was found in.
 */
final class VideoAddress
{
    public const YOUTUBE = 'youtube';

    public const VIMEO = 'vimeo';

    /**
     * The page a person watches the video on, and links that lead to it.
     */
    public const PAGE = 'page';

    /**
     * The player an iframe holds.
     */
    public const EMBED = 'embed';

    /**
     * A still of the video, served by its host.
     */
    public const THUMBNAIL = 'thumbnail';

    /**
     * Path segments YouTube uses where an id would otherwise be.
     *
     * Both are eleven characters long, as an id is, and name a playlist and a
     * channel's live stream rather than any one video.
     */
    private const NOT_AN_ID = ['videoseries', 'live_stream'];

    /**
     * Holds what was read from an address.
     *
     * @param  string  $provider  One of the provider constants.
     * @param  string  $id  What the provider calls the video.
     * @param  string  $form  One of the form constants.
     * @param  string  $hash  The second half of an unlisted Vimeo video's name, if it has one.
     * @param  int  $at  Where the id starts in the address it was read from.
     */
    private function __construct(
        public readonly string $provider,
        public readonly string $id,
        public readonly string $form,
        public readonly string $hash = '',
        private readonly int $at = 0
    ) {}

    /**
     * Read a video out of an address, if the address is one.
     *
     * @param  string  $url  Address, with or without a scheme.
     */
    public static function parse(string $url): ?self
    {
        // Asked of every address on a page, nearly all of which are neither.
        if (stripos($url, 'youtu') === false && stripos($url, 'ytimg') === false && stripos($url, 'vimeo') === false) {
            return null;
        }

        return self::youtube($url) ?? self::vimeo($url);
    }

    /**
     * The name a video goes by in a map of replacements, whatever its address.
     */
    public function key(): string
    {
        return 'video:'.$this->provider.':'.$this->id;
    }

    /**
     * The address this was read from, naming another video instead.
     *
     * Between two videos on the same host only the id changes, so the player
     * settings, the start time and the privacy-friendly domain a page chose
     * all survive. Between two hosts none of those mean anything, and the
     * other host's plain address for the same kind of thing is used.
     *
     * @param  string  $url  The address this was parsed from.
     * @param  self  $to  The video to name.
     * @return string|null Null when the other host has nothing of this kind.
     */
    public function into(string $url, self $to): ?string
    {
        if ($to->provider !== $this->provider) {
            return $this->form === self::THUMBNAIL ? null : $to->address($this->form);
        }

        if ($this->provider === self::YOUTUBE) {
            $swapped = substr_replace($url, $to->id, $this->at, strlen($this->id));

            // A looping player names its own video a second time.
            return str_replace('playlist='.$this->id, 'playlist='.$to->id, $swapped);
        }

        if ($this->form === self::PAGE) {
            $length = strlen($this->id) + ($this->hash === '' ? 0 : 1 + strlen($this->hash));

            return substr_replace($url, $to->id.($to->hash === '' ? '' : '/'.$to->hash), $this->at, $length);
        }

        return self::withHash(substr_replace($url, $to->id, $this->at, strlen($this->id)), $to->hash);
    }

    /**
     * This video's plain address, in one of the forms.
     *
     * @param  string  $form  One of the form constants.
     */
    public function address(string $form): string
    {
        if ($this->provider === self::YOUTUBE) {
            return match ($form) {
                self::EMBED => 'https://www.youtube.com/embed/'.$this->id,
                self::THUMBNAIL => 'https://i.ytimg.com/vi/'.$this->id.'/hqdefault.jpg',
                default => 'https://www.youtube.com/watch?v='.$this->id,
            };
        }

        if ($form === self::EMBED) {
            return 'https://player.vimeo.com/video/'.$this->id.($this->hash === '' ? '' : '?h='.$this->hash);
        }

        return 'https://vimeo.com/'.$this->id.($this->hash === '' ? '' : '/'.$this->hash);
    }

    /**
     * Read a YouTube video out of an address.
     *
     * @param  string  $url  Address.
     */
    private static function youtube(string $url): ?self
    {
        $patterns = [
            '~^(?:https?:)?//(?:www\.|m\.|music\.)?youtube(?:-nocookie)?\.com/(?:embed|v|e)/([\w-]{11})(?![\w-])~i' => self::EMBED,
            '~^(?:https?:)?//(?:www\.|m\.|music\.)?youtube\.com/(?:shorts|live)/([\w-]{11})(?![\w-])~i' => self::PAGE,
            '~^(?:https?:)?//(?:www\.|m\.|music\.)?youtube\.com/watch\?(?:[^#]*&)?v=([\w-]{11})(?![\w-])~i' => self::PAGE,
            '~^(?:https?:)?//youtu\.be/([\w-]{11})(?![\w-])~i' => self::PAGE,
            '~^(?:https?:)?//(?:i\d?\.ytimg|img\.youtube)\.com/vi(?:_webp)?/([\w-]{11})/~i' => self::THUMBNAIL,
        ];

        foreach ($patterns as $pattern => $form) {
            if (preg_match($pattern, $url, $found, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            if (in_array(strtolower($found[1][0]), self::NOT_AN_ID, true)) {
                return null;
            }

            return new self(self::YOUTUBE, $found[1][0], $form, '', (int) $found[1][1]);
        }

        return null;
    }

    /**
     * Read a Vimeo video out of an address.
     *
     * An unlisted video is named in two parts, and the player and the page
     * carry the second part in different places.
     *
     * @param  string  $url  Address.
     */
    private static function vimeo(string $url): ?self
    {
        if (preg_match('~^(?:https?:)?//player\.vimeo\.com/video/(\d+)(?![\w-])~i', $url, $found, PREG_OFFSET_CAPTURE) === 1) {
            $hash = preg_match('~[?&]h=([0-9a-f]+)(?:[&#]|$)~i', $url, $named) === 1 ? $named[1] : '';

            return new self(self::VIMEO, $found[1][0], self::EMBED, $hash, (int) $found[1][1]);
        }

        if (preg_match('~^(?:https?:)?//(?:www\.)?vimeo\.com/(\d+)(?:/([0-9a-f]+))?(?=$|[/?#])~i', $url, $found, PREG_OFFSET_CAPTURE) === 1) {
            return new self(self::VIMEO, $found[1][0], self::PAGE, isset($found[2]) ? $found[2][0] : '', (int) $found[1][1]);
        }

        return null;
    }

    /**
     * A Vimeo player address carrying one unlisted hash, or none.
     *
     * @param  string  $url  Player address.
     * @param  string  $hash  Hash to carry, or an empty string for a public video.
     */
    private static function withHash(string $url, string $hash): string
    {
        $fragment = '';
        $at = strpos($url, '#');

        if ($at !== false) {
            $fragment = substr($url, $at);
            $url = substr($url, 0, $at);
        }

        $at = strpos($url, '?');
        $head = $at === false ? $url : substr($url, 0, $at);
        $pairs = $at === false ? [] : explode('&', substr($url, $at + 1));

        $pairs = array_values(
            array_filter(
                $pairs,
                static fn (string $pair): bool => $pair !== '' && ! str_starts_with(strtolower($pair), 'h=')
            )
        );

        if ($hash !== '') {
            array_unshift($pairs, 'h='.$hash);
        }

        return $head.($pairs === [] ? '' : '?'.implode('&', $pairs)).$fragment;
    }
}
