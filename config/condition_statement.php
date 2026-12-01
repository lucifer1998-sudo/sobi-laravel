<?php

/*
| The apartment condition statement (long stays), after blue-re's. A listing's
| checklist is built from these: one room of each type, a bedroom per bedroom
| and a bathroom per full bathroom (a half bath when there is one), each with
| its items. Staff can switch rooms and items off and add their own per
| listing. Names here are English for staff and the signed PDF; guests see
| them translated by key.
*/

$room = ['floors', 'walls_ceiling', 'doors', 'door_locks', 'lighting', 'windows_screens', 'window_coverings'];

return [

    'room_types' => [
        'living_room' => ['name' => 'Living room', 'items' => [...$room, 'smoke_detector', 'fireplace']],
        'kitchen' => ['name' => 'Kitchen', 'items' => [...$room, 'cabinets', 'counters', 'stove_oven', 'refrigerator', 'dishwasher', 'sink_plumbing', 'garbage_disposal', 'fire_extinguisher']],
        'dining_room' => ['name' => 'Dining room', 'items' => [...$room, 'smoke_detector']],
        'bedroom' => ['name' => 'Bedroom', 'items' => [...$room, 'closets', 'smoke_detector']],
        'bathroom' => ['name' => 'Bathroom', 'items' => [...$room, 'sink_plumbing', 'bath_shower', 'toilet']],
        'half_bath' => ['name' => 'Half bath', 'items' => [...$room, 'sink_plumbing', 'toilet']],
        'other' => ['name' => 'Other', 'items' => ['heating', 'air_conditioning', 'stairs', 'hallways', 'lawn_garden', 'patio_deck', 'parking', 'keys']],
    ],

    'items' => [
        'floors' => 'Floors and floor coverings',
        'walls_ceiling' => 'Walls and ceiling',
        'doors' => 'Doors',
        'door_locks' => 'Door locks and hardware',
        'lighting' => 'Light fixtures',
        'windows_screens' => 'Windows and screens',
        'window_coverings' => 'Window coverings',
        'smoke_detector' => 'Smoke detector',
        'fireplace' => 'Fireplace',
        'cabinets' => 'Cabinets',
        'counters' => 'Counters',
        'stove_oven' => 'Stove, oven and range hood',
        'refrigerator' => 'Refrigerator',
        'dishwasher' => 'Dishwasher',
        'sink_plumbing' => 'Sink and plumbing',
        'garbage_disposal' => 'Garbage disposal',
        'fire_extinguisher' => 'Fire extinguisher',
        'closets' => 'Closets',
        'bath_shower' => 'Bath and shower',
        'toilet' => 'Toilet',
        'heating' => 'Heating',
        'air_conditioning' => 'Air conditioning',
        'stairs' => 'Stairs',
        'hallways' => 'Hallways',
        'lawn_garden' => 'Lawn and garden',
        'patio_deck' => 'Patio, terrace or deck',
        'parking' => 'Parking areas',
        'keys' => 'Keys received',
    ],

    // How each item is: good, or a problem the guest describes.
    'statuses' => ['good', 'needs_attention', 'damaged'],

    'max_photos_per_item' => 5,

    'max_photo_kilobytes' => 10240,
];
