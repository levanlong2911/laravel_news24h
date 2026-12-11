{{-- The world of a film (idea.world of moto-script-ideas-v1 under MotoScriptIdeas 1.1.0, story.world of moto-script-v4 under MotoScript 4.3.0), shown as written; earlier runs have none and show nothing. --}}
@foreach(['design_place' => 'Nơi thiết kế', 'assembly_place' => 'Nơi lắp ráp', 'reveal_place' => 'Nơi ra mắt', 'ride_place' => 'Nơi chạy', 'design_connection' => 'Gắn với thiết kế'] as $worldKey => $worldLabel)
    @if(is_string($world[$worldKey] ?? null))
        <div class="line"><span class="k">{{ $worldLabel }}</span><span class="v">{{ $world[$worldKey] }}</span></div>
    @endif
@endforeach
