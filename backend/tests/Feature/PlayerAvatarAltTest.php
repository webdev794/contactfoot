<?php

// B297: on the For clubs and Free agents cards the player's name is the heading right after the photo, so the photo is
// decorative (alt="") and a screen reader reads the name once, as in the Compare players header.

it('marks the card photos of For clubs and Free agents as decorative (the name is the heading next to them)', function (string $page) {
    $source = (string) file_get_contents(resource_path('js/pages/'.$page));
    preg_match_all('/<PlayerAvatar\b[^>]*>/', $source, $tags);
    expect($tags[0])->not->toBeEmpty();
    foreach ($tags[0] as $tag) {
        expect($tag)->toContain(' decorative');
    }
})->with(['clubs/index.tsx', 'free-agents/index.tsx']);
