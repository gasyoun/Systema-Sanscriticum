<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SupportSmallTalk;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SupportSmallTalkPhraseTest extends TestCase
{
    #[DataProvider('texts')]
    public function test_existing_multitoken_phrases_and_content_guard(string $text, ?string $expected): void
    {
        $this->assertSame($expected, SupportSmallTalk::kind($text));
    }

    public static function texts(): array
    {
        return [
            'day greeting' => ['Добрый день!', 'greeting'],
            'evening greeting' => ['Добрый вечер', 'greeting'],
            'morning greeting' => ['Доброе утро', 'greeting'],
            'case and whitespace' => ['ДоБрЫй   ДЕНЬ!', 'greeting'],
            'punctuation and courtesy' => ['ДОБРОЕ — УТРО, всем!', 'greeting'],
            'courtesy after phrase' => ['Добрый день вам', 'greeting'],
            'English thanks' => ['Thank you!', 'thanks'],
            'English case' => ['THANK YOU', 'thanks'],
            'multiple greetings' => ['Добрый день, добрый вечер!', 'greeting'],
            'multiple thanks' => ['Thank you, thank you!', 'thanks'],
            'greeting wins over thanks' => ['Thank you, здравствуйте!', 'greeting'],
            'greeting phrase wins over thanks' => ['Спасибо, добрый вечер!', 'greeting'],
            'existing thanks' => ['Спасибо большое', 'thanks'],
            'existing greeting prefix' => ['Намасте', 'greeting'],
            'existing greeting token' => ['Добрый', 'greeting'],
            'existing formal greeting' => ['Здравствуйте!', 'greeting'],
            'mixed question' => ['Добрый день, сколько стоит курс?', null],
            'mixed morning question' => ['Доброе утро! Вопрос по уроку', null],
            'mixed English question' => ['Thank you, when is the lesson?', null],
            'mixed thanks and greeting with content' => ['Спасибо, добрый день, нужна запись', null],
            'greeting prefix with content' => ['Нам нужен урок', null],
            'standalone day' => ['День', null],
            'standalone evening' => ['вечер', null],
            'standalone morning' => ['утро', null],
            'standalone thank' => ['thank', null],
            'standalone you' => ['you', null],
            'standalone adjective not already a greeting' => ['доброе', null],
            'ordinary lesson text' => ['Урок завтра утром', null],
            'near phrase English' => ['thank yourself', null],
            'near phrase Russian' => ['добрый дневник', null],
            'extra content token' => ['Добрый день день', null],
            'courtesy only' => ['пожалуйста', null],
            'punctuation only' => ['!?', null],
        ];
    }
}
