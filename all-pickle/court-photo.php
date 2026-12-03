<?php

// Put approved venue photos in images/courts and name them by court ID.
function courtPhotoPath(int $courtID): ?string {
    if($courtID < 1) {
        return null;
    }

    foreach(['webp', 'jpg', 'jpeg', 'png'] as $extension) {
        $file='images/courts/'.$courtID.'.'.$extension;
        if(is_file(__DIR__.'/../'.$file)) {
            return '../'.$file;
        }
    }

    $stock=[3=>'Court 1.jpg', 4=>'Court 2.jpg', 5=>'Court 3.jpg', 6=>'Court 4.jpg'];
    $name=$stock[$courtID] ?? null;
    return $name!==null && is_file(__DIR__.'/../images/'.$name) ? '../images/'.rawurlencode($name) : null;
}

function showCourtPhoto(int $courtID): void {
    $photo=courtPhotoPath($courtID);
    if($photo===null) {
        echo '<div class="ap-court-photo ap-court-placeholder">No court image</div>';
        return;
    }

    echo '<img class="ap-court-photo" src="'.htmlspecialchars($photo).'" alt="" width="640" height="360" loading="lazy" decoding="async">';
}
