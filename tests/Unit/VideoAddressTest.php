<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Media\VideoAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A hosted video is one video, whichever address a page used for it.
 *
 * @covers \CloudCatch\StatamicTranslator\Media\VideoAddress
 */
final class VideoAddressTest extends TestCase
{
    private const ENGLISH = 'dQw4w9WgXcQ';

    private const SPANISH = '9bZkp7q19f0';

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    public static function youtubeAddresses(): array
    {
        return [
            'watch page' => ['https://www.youtube.com/watch?v='.self::ENGLISH, VideoAddress::PAGE],
            'watch page, v not first' => ['https://www.youtube.com/watch?feature=share&v='.self::ENGLISH.'&t=10', VideoAddress::PAGE],
            'no www' => ['https://youtube.com/watch?v='.self::ENGLISH, VideoAddress::PAGE],
            'mobile' => ['https://m.youtube.com/watch?v='.self::ENGLISH, VideoAddress::PAGE],
            'short link' => ['https://youtu.be/'.self::ENGLISH.'?t=42', VideoAddress::PAGE],
            'shorts' => ['https://www.youtube.com/shorts/'.self::ENGLISH, VideoAddress::PAGE],
            'player' => ['https://www.youtube.com/embed/'.self::ENGLISH.'?rel=0', VideoAddress::EMBED],
            'player without cookies' => ['https://www.youtube-nocookie.com/embed/'.self::ENGLISH, VideoAddress::EMBED],
            'no scheme' => ['//www.youtube.com/embed/'.self::ENGLISH, VideoAddress::EMBED],
            'plain http' => ['http://www.youtube.com/embed/'.self::ENGLISH, VideoAddress::EMBED],
            'still' => ['https://i.ytimg.com/vi/'.self::ENGLISH.'/hqdefault.jpg', VideoAddress::THUMBNAIL],
            'still as webp' => ['https://i.ytimg.com/vi_webp/'.self::ENGLISH.'/maxresdefault.webp', VideoAddress::THUMBNAIL],
            'still, old host' => ['https://img.youtube.com/vi/'.self::ENGLISH.'/0.jpg', VideoAddress::THUMBNAIL],
        ];
    }

    /**
     * @param  string  $url  Address.
     * @param  string  $form  The form it is in.
     */
    #[DataProvider('youtubeAddresses')]
    public function test_a_youtube_video_is_recognised_in_every_address_it_goes_by(string $url, string $form): void
    {
        $video = VideoAddress::parse($url);

        $this->assertNotNull($video, $url);
        $this->assertSame(VideoAddress::YOUTUBE, $video->provider);
        $this->assertSame(self::ENGLISH, $video->id);
        $this->assertSame($form, $video->form);
        $this->assertSame('video:youtube:'.self::ENGLISH, $video->key());
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function notVideos(): array
    {
        return [
            'a channel' => ['https://www.youtube.com/@acme'],
            'a playlist player' => ['https://www.youtube.com/embed/videoseries?list=PL123'],
            'the front page' => ['https://www.youtube.com/'],
            'an id that is too short' => ['https://youtu.be/abc'],
            'a page about youtube' => ['https://example.com/youtube/watch?v='.self::ENGLISH],
            'a lookalike host' => ['https://notyoutube.com/watch?v='.self::ENGLISH],
            'vimeo, not a video' => ['https://vimeo.com/channels/staffpicks'],
            'an image' => ['https://example.com/wp-content/uploads/hero.jpg'],
            'nothing' => [''],
        ];
    }

    /**
     * @param  string  $url  Address.
     */
    #[DataProvider('notVideos')]
    public function test_an_address_that_names_no_video_is_not_one(string $url): void
    {
        $this->assertNull(VideoAddress::parse($url));
    }

    /**
     * @return array<string, array{0:string, 1:string}>
     */
    public static function youtubeSwaps(): array
    {
        return [
            'player keeps its settings' => [
                'https://www.youtube-nocookie.com/embed/'.self::ENGLISH.'?rel=0&start=5',
                'https://www.youtube-nocookie.com/embed/'.self::SPANISH.'?rel=0&start=5',
            ],
            'short link keeps its time' => [
                'https://youtu.be/'.self::ENGLISH.'?t=42',
                'https://youtu.be/'.self::SPANISH.'?t=42',
            ],
            'watch page keeps the rest' => [
                'https://www.youtube.com/watch?feature=share&v='.self::ENGLISH.'&t=10#top',
                'https://www.youtube.com/watch?feature=share&v='.self::SPANISH.'&t=10#top',
            ],
            'still keeps its size' => [
                'https://i.ytimg.com/vi/'.self::ENGLISH.'/maxresdefault.jpg',
                'https://i.ytimg.com/vi/'.self::SPANISH.'/maxresdefault.jpg',
            ],
            'a loop names itself twice' => [
                'https://www.youtube.com/embed/'.self::ENGLISH.'?loop=1&playlist='.self::ENGLISH,
                'https://www.youtube.com/embed/'.self::SPANISH.'?loop=1&playlist='.self::SPANISH,
            ],
            'no scheme stays that way' => [
                '//www.youtube.com/embed/'.self::ENGLISH,
                '//www.youtube.com/embed/'.self::SPANISH,
            ],
        ];
    }

    /**
     * @param  string  $from  Address on the page.
     * @param  string  $expected  Address after the swap.
     */
    #[DataProvider('youtubeSwaps')]
    public function test_a_swap_changes_which_video_and_nothing_else(string $from, string $expected): void
    {
        $to = VideoAddress::parse('https://youtu.be/'.self::SPANISH);

        $this->assertSame($expected, VideoAddress::parse($from)->into($from, $to));
    }

    public function test_a_vimeo_video_is_recognised_on_its_page_and_in_its_player(): void
    {
        $page = VideoAddress::parse('https://vimeo.com/76979871');
        $player = VideoAddress::parse('https://player.vimeo.com/video/76979871?title=0');

        $this->assertSame(VideoAddress::VIMEO, $page->provider);
        $this->assertSame(VideoAddress::PAGE, $page->form);
        $this->assertSame(VideoAddress::EMBED, $player->form);
        $this->assertSame('video:vimeo:76979871', $page->key());
        $this->assertSame($page->key(), $player->key());
    }

    public function test_an_unlisted_vimeo_video_carries_its_hash(): void
    {
        $page = VideoAddress::parse('https://vimeo.com/76979871/0a1b2c3d4e');
        $player = VideoAddress::parse('https://player.vimeo.com/video/76979871?h=0a1b2c3d4e&title=0');

        $this->assertSame('0a1b2c3d4e', $page->hash);
        $this->assertSame('0a1b2c3d4e', $player->hash);
    }

    public function test_a_vimeo_player_is_given_the_other_videos_hash(): void
    {
        $from = 'https://player.vimeo.com/video/76979871?h=0a1b2c3d4e&title=0#t=5s';
        $to = VideoAddress::parse('https://vimeo.com/22439234/ffee001122');

        $this->assertSame(
            'https://player.vimeo.com/video/22439234?h=ffee001122&title=0#t=5s',
            VideoAddress::parse($from)->into($from, $to)
        );
    }

    public function test_a_vimeo_player_loses_a_hash_the_other_video_does_not_need(): void
    {
        $from = 'https://player.vimeo.com/video/76979871?h=0a1b2c3d4e&title=0';
        $to = VideoAddress::parse('https://vimeo.com/22439234');

        $this->assertSame(
            'https://player.vimeo.com/video/22439234?title=0',
            VideoAddress::parse($from)->into($from, $to)
        );
    }

    public function test_a_vimeo_page_is_given_the_other_videos_hash(): void
    {
        $from = 'https://vimeo.com/76979871/0a1b2c3d4e?share=copy';
        $to = VideoAddress::parse('https://player.vimeo.com/video/22439234?h=ffee001122');

        $this->assertSame(
            'https://vimeo.com/22439234/ffee001122?share=copy',
            VideoAddress::parse($from)->into($from, $to)
        );
    }

    public function test_a_video_on_the_other_host_is_shown_in_the_same_kind_of_address(): void
    {
        $youtube = 'https://www.youtube.com/embed/'.self::ENGLISH.'?rel=0';
        $vimeo = VideoAddress::parse('https://vimeo.com/22439234/ffee001122');

        $this->assertSame(
            'https://player.vimeo.com/video/22439234?h=ffee001122',
            VideoAddress::parse($youtube)->into($youtube, $vimeo),
            'A player becomes a player. The settings were the other host\'s and are not carried over.'
        );

        $link = 'https://vimeo.com/22439234';

        $this->assertSame(
            'https://www.youtube.com/watch?v='.self::SPANISH,
            VideoAddress::parse($link)->into($link, VideoAddress::parse('https://youtu.be/'.self::SPANISH))
        );
    }

    public function test_a_still_is_not_swapped_for_a_video_on_another_host(): void
    {
        $still = 'https://i.ytimg.com/vi/'.self::ENGLISH.'/hqdefault.jpg';

        $this->assertNull(
            VideoAddress::parse($still)->into($still, VideoAddress::parse('https://vimeo.com/22439234')),
            'Vimeo has no address for a still that can be worked out from the video.'
        );
    }
}
