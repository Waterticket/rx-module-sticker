# 스티커 모듈 서드파티 연동 가이드

다른 모듈, 애드온, 스킨에서 `{@sticker:30146|30153}` 형식의 스티커 코드를 실제 이미지나 동영상으로 표시하는 방법을 설명합니다.

## 스티커 코드

```
{@sticker:스티커번호|파일번호}
```

- 스티커번호(`sticker_srl`): 스티커 묶음의 번호
- 파일번호(`sticker_file_srl`): 묶음 안에 있는 개별 이미지의 번호

두 번호가 서로 맞지 않으면 없는 스티커로 처리합니다.

## 어떤 방법을 쓸까

| 상황 | 방법 |
|---|---|
| 본문에 섞인 코드를 스티커로 바꾸고 싶다 | [`replaceStickerCodes()`](#1-php-본문의-코드를-치환) |
| 주소와 제목만 받아 직접 출력하고 싶다 | [`getStickerMediaByCodes()`](#2-php-데이터만-불러오기) |
| 브라우저에서 불러오고 싶다 | [`sticker.getStickerMediaList`](#3-javascript-json-api) |

크기, 링크, 대체 문구 같은 표시 방식은 스티커 모듈이 아니라 각 서비스와 스킨에서 정합니다.

- **PHP를 기본으로 사용하세요.** 서버에서 한 번에 출력되므로 스티커가 바로 보이고 추가 요청이 없습니다. 모듈은 물론 [스킨](#스킨에서-사용하기)에서도 호출할 수 있습니다.
- **JavaScript는** 더보기나 실시간 채팅처럼 페이지가 열린 뒤 내용이 추가되는 화면에 사용하세요.

세 방법 모두 스티커를 하나든 여러 개든 처리하며, **구매 여부는 검사하지 않습니다.** 스티커를 작성하거나 저장하는 기능을 만든다면 [작성 권한 확인](#작성-권한-확인)을 참고하세요.

## 설치 여부 확인

스티커 모듈이 없거나 이 기능이 없는 이전 버전일 수 있다면 먼저 확인합니다.

```php
if (class_exists('StickerModel') && method_exists('StickerModel', 'replaceStickerCodes')) {
    $html = StickerModel::getInstance()->replaceStickerCodes($html);
}
```

## 1. PHP: 본문의 코드를 치환

```php
replaceStickerCodes(string $content, int $size = 140): string
```

```php
$oStickerModel = StickerModel::getInstance();

// HTML 본문을 100px 크기로 치환
$html = $oStickerModel->replaceStickerCodes($html, 100);

// 일반 텍스트는 반드시 먼저 이스케이프
$html = $oStickerModel->replaceStickerCodes(escape($text));
```

- 이미지는 `<img>`, MP4는 `<video>`로 출력하고 스티커 상세 페이지로 링크합니다.
- 없거나 정지된 스티커는 모듈 설정의 삭제된 스티커 문구로 바꿉니다.
- 데이터 절약 모드(`txtmode` 쿠키)에서는 제목 링크만 출력합니다.

주의할 점:

- 코드 외의 내용은 그대로 반환합니다. XSS 필터링은 호출하는 쪽에서 해야 합니다.
- 결과가 HTML 태그이므로 `title="..."` 같은 속성 안의 코드에는 쓰지 마세요.

### 목록에서 사용하기

여러 글을 반복해서 치환할 때는 본문을 먼저 한꺼번에 넘기세요. 같은 요청에서 불러온 스티커는 다시 조회하지 않으므로 쿼리가 한 번만 실행됩니다.

```php
$oStickerModel->getStickerMediaByCodes(array_column($list, 'content'));
foreach ($list as $item) {
    $item->content = $oStickerModel->replaceStickerCodes($item->content);
}
```

이 방법은 모듈의 뷰나 트리거에서도, 스킨에서도 쓸 수 있습니다.

## 2. PHP: 데이터만 불러오기

```php
getStickerMediaByCodes(string|array $codes): array
```

```php
// 단일
$code = '30146|30153';
$sticker = $oStickerModel->getStickerMediaByCodes($code)[$code];

// 묶음
$stickers = $oStickerModel->getStickerMediaByCodes(['30146|30153', '30146|30154']);
foreach ($stickers as $code => $sticker) {
    if (!$sticker->valid) {
        continue;
    }
    // $sticker->type, $sticker->url 등을 사용
}
```

- `30146|30153`, `{@sticker:30146|30153}`, 코드가 포함된 본문을 모두 받습니다.
- 본문을 넘기면 `10|20`처럼 `숫자|숫자` 형태인 일반 텍스트도 코드로 인식해 `valid`가 `false`인 항목으로 반환합니다. 본문의 스티커만 정확히 골라야 한다면 [작성 권한 확인](#작성-권한-확인)의 예제처럼 코드를 먼저 추출하세요.
- 반환 배열의 키는 `스티커번호|파일번호`입니다. 필드는 [반환 필드](#반환-필드)를 참고하세요.
- 입력에 코드가 없으면 빈 배열을 반환합니다.
- DB 조회에 실패하면 `Rhymix\Framework\Exceptions\QueryError` 예외가 발생합니다. `replaceStickerCodes()`도 같습니다.

### 스킨에서 사용하기

댓글 요약처럼 이미 링크 안에 있는 자리에는 링크가 포함된 `replaceStickerCodes()` 대신 데이터를 받아 직접 출력합니다. 다음은 Blade 스킨의 댓글 목록 예제입니다.

```blade
@php
	// 목록의 스티커를 한꺼번에 불러와 두면 아래에서 다시 조회하지 않음
	$has_sticker = method_exists('StickerModel', 'getStickerMediaByCodes');
	if ($has_sticker) {
		$contents = [];
		foreach ($comment_list ?: [] as $comment) {
			$contents[] = $comment->get('content');
		}
		StickerModel::getInstance()->getStickerMediaByCodes($contents);
	}
@endphp

@foreach ($comment_list ?: [] as $comment)
	@php
		$summary = $comment->getSummary(100);
		$is_sticker = preg_match('/^\x7B@sticker:[0-9]+\|[0-9]+\x7D$/i', $summary);
		$sticker = $is_sticker && $has_sticker ? current(StickerModel::getInstance()->getStickerMediaByCodes($summary)) : null;
	@endphp
	@if ($sticker && $sticker->valid && $sticker->type === 'video')
		<video class="my-sticker" src="{{ $sticker->url }}" poster="{{ $sticker->poster }}" aria-label="{{ $sticker->title|autoescape }}" autoplay muted loop playsinline></video>
	@elseif ($sticker && $sticker->valid)
		<img class="my-sticker" src="{{ $sticker->url }}" alt="{{ $sticker->title|autoescape }}" />
	@else
		{!! $is_sticker ? '[스티커]' : $summary !!}
	@endif
@endforeach
```

크기는 스킨의 CSS에서 정합니다.

```css
.my-sticker {
	width: 32px;
	height: 32px;
	object-fit: cover;
}
```

템플릿 안에서는 다음 두 가지를 주의하세요.

- 정규식에 `{@sticker:...}`를 그대로 쓰면 템플릿 문법으로 처리되어 깨집니다. 중괄호를 `\x7B`, `\x7D`로 쓰세요.
- 화살표 함수 `fn($item) => ...`는 매개변수까지 템플릿 변수로 변환되어 문법 오류가 납니다. `foreach`를 쓰세요.

데이터 절약 모드를 지원하려면 `empty($_COOKIE['txtmode'])`일 때만 이미지를 출력하세요.

## 3. JavaScript: JSON API

| 항목 | 값 |
|---|---|
| 액션 | `sticker.getStickerMediaList` |
| 요청 방식 | POST (`exec_json`) |
| 파라미터 | `stickers`: 쉼표로 구분한 코드 문자열 |
| 최대 개수 | 중복을 제외하고 200개 |

```js
exec_json('sticker.getStickerMediaList', {
    stickers: '30146|30153,30146|30154'
}, function (data) {
    data.stickers.forEach(function (sticker) {
        if (!sticker.valid) return;

        const isVideo = sticker.type === 'video';
        const el = document.createElement(isVideo ? 'video' : 'img');
        if (isVideo) {
            el.poster = sticker.poster;
            el.autoplay = el.muted = el.loop = el.playsInline = true;
        }
        el.src = sticker.url;
        el.width = el.height = 100;
        document.querySelector('#target').append(el);
    });
});
```

응답 예시:

```json
{
  "error": 0,
  "message": "success",
  "stickers": [
    {
      "code": "30146|30153",
      "sticker_srl": 30146,
      "sticker_file_srl": 30153,
      "valid": true,
      "title": "스티커 제목",
      "type": "image",
      "url": "/files/attach/images/2026/08/29/example.jpg",
      "poster": "/files/attach/images/2026/08/29/example.jpg",
      "link": "/sticker/30146"
    },
    {
      "code": "1|2",
      "sticker_srl": 1,
      "sticker_file_srl": 2,
      "valid": false
    }
  ]
}
```

- 중복된 코드는 한 번만, 처음 나온 순서대로 반환합니다.
- 일부 스티커가 없어도 요청은 성공합니다. 스티커마다 `valid`를 확인하세요.
- 코드가 없거나 200개를 넘으면 `error`가 `-1`입니다.
- CSRF 검사가 있어 같은 사이트에서만 호출할 수 있습니다.
- 일반 GET 요청으로는 JSON을 받을 수 없습니다.

## 반환 필드

| 필드 | 타입 | 설명 |
|---|---|---|
| `code` | string | `스티커번호\|파일번호` |
| `sticker_srl` | int | 스티커번호 |
| `sticker_file_srl` | int | 파일번호 |
| `valid` | bool | 표시 가능 여부. 없거나, 번호가 맞지 않거나, 정지된 스티커는 `false` |
| `title` | string | 스티커 제목 |
| `type` | string | `image` 또는 `video` |
| `url` | string | 이미지 또는 MP4 파일 경로 |
| `poster` | string | 동영상의 미리보기 이미지. 이미지 스티커는 `url`과 같음 |
| `link` | string | 스티커 상세 페이지 주소 |

- `valid`가 `false`이면 `title`부터 `link`까지의 필드는 없습니다.
- `title`은 저장할 때 이미 이스케이프된 값입니다. PHP에서는 `escape($sticker->title, false)`로 출력해 이중 이스케이프를 막으세요.

## 작성 권한 확인

스티커를 작성하거나 저장하는 기능에서는 저장 시점에 서버에서 두 가지를 모두 확인해야 합니다.

```php
$logged_info = Context::get('logged_info');
$member_srl = $logged_info ? $logged_info->member_srl : 0;

// 본문에서 스티커 코드만 추출
preg_match_all('/{@sticker:[0-9]+\|[0-9]+}/i', $content, $matches);
foreach ($oStickerModel->getStickerMediaByCodes($matches[0]) as $sticker) {
    // valid: 스티커가 있고 정지되지 않았는지
    // _canUseSticker: 기본 스티커이거나 구매했는지 (관리자는 항상 허용)
    if (!$sticker->valid || !$oStickerModel->_canUseSticker($member_srl, $sticker->sticker_srl, $logged_info)) {
        return new BaseObject(-1, '사용할 수 없는 스티커입니다.');
    }
}
```

일반 댓글과 게시글은 스티커 모듈이 트리거로 직접 검사하므로 따로 확인하지 않아도 됩니다.
