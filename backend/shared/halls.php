<?php
    // Blocks and halls, shared by the rep app and the admin portal.
    //
    // The admin names every block ("BLOCK D") and the halls in it ("2ND FLOOR HALL A").
    // Timetable rows name a block and a hall as text; they are matched to the admin's
    // list by a key that ignores capitals, spaces and punctuation, so
    // "Block D / 2nd floor, hall A" matches "BLOCK D / 2ND FLOOR HALL A".
    // A leading word "BLOCK" is ignored for blocks, so "BLOCK D" and "D" are the same.
    //
    // Floors are optional: a hall can be put on one of its block's floors.
    //
    // A restricted block hides all of its halls, a restricted floor all the halls on it,
    // and a restricted hall is hidden even in an open block or on an open floor. Hidden
    // halls are left out of the free-hall calculation, so they never appear in Browse
    // Halls and can't be booked.
    //
    // Needs a db() function (each backend has its own).

    // "2nd Floor, Hall A" -> "2NDFLOORHALLA"
    function place_key(?string $text): string {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($text ?? '', 'UTF-8'));
    }

    // "Block D" -> "D", "BLOCK-D" -> "D", "D" -> "D"
    function block_key(?string $text): string {
        $key = place_key($text);
        if (strlen($key) > 5 && str_starts_with($key, 'BLOCK')) {
            $key = substr($key, 5);
        }
        return $key;
    }

    // Display name and key of a block or hall, from the admin's form.
    function place_name(string $text): string {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $text)), 'UTF-8');
    }

    // SQL condition: the hall h (joined with its block bl) can be shown and booked.
    const HALL_IS_OPEN_SQL = "h.is_active = 1 AND h.is_restricted = 0 AND bl.is_restricted = 0
        AND NOT EXISTS (SELECT 1 FROM floors fl WHERE fl.id = h.floor_id AND fl.is_restricted = 1)";

    // The admin's hall for a timetable row's block and hall text, or null.
    // Tried in order:
    //   1. a link the admin made for exactly this spelling (hall_aliases),
    //   2. the block and the hall both match,
    //   3. no block given: a hall with that name, if only one block has it,
    //      or the hall text includes the block ("BLOCK D 2ND FLOOR HALL A").
    
    function match_hall(?string $blockText, ?string $hallText): ?int {
        $bk = block_key($blockText);
        $hk = place_key($hallText);
        if ($hk === '') {
            return null;
        }

        $stmt = db()->prepare("SELECT hall_id FROM hall_aliases WHERE block_key = ? AND hall_key = ?");
        $stmt->bind_param("ss", $bk, $hk);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            return (int)$row['hall_id'];
        }

        if ($bk !== '') {
            $stmt = db()->prepare(
                "SELECT h.id FROM halls h JOIN blocks bl ON bl.id = h.block_id
                 WHERE bl.name_key = ? AND h.name_key = ?"
            );
            $stmt->bind_param("ss", $bk, $hk);
        } else {
            $combined = block_key($hallText);
            $stmt = db()->prepare(
                "SELECT h.id FROM halls h JOIN blocks bl ON bl.id = h.block_id
                 WHERE h.name_key = ? OR CONCAT(bl.name_key, h.name_key) = ?
                 LIMIT 2"
            );
            $stmt->bind_param("ss", $hk, $combined);
        }
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return count($rows) === 1 ? (int)$rows[0]['id'] : null;
    }

    // Links saved timetable rows whose hall wasn't found to the admin's halls, once
    // they match (after a hall is added, renamed or linked). Returns how many were linked.
    function relink_unmatched_entries(): int {
        $groups = db()->query(
            "SELECT DISTINCT block_raw, hall_raw, block_key, hall_key
             FROM timetable_entries WHERE hall_id IS NULL AND hall_key <> ''"
        )->fetch_all(MYSQLI_ASSOC);

        $linked = 0;
        foreach ($groups as $g) {
            $hallId = match_hall($g['block_raw'], $g['hall_raw']);
            if ($hallId === null) {
                continue;
            }
            $stmt = db()->prepare(
                "UPDATE timetable_entries SET hall_id = ?
                 WHERE hall_id IS NULL AND block_key = ? AND hall_key = ?"
            );
            $stmt->bind_param("iss", $hallId, $g['block_key'], $g['hall_key']);
            $stmt->execute();
            $linked += $stmt->affected_rows;
            $stmt->close();
        }
        return $linked;
    }

    // Works out the free halls again for the current semester (if there is one).
    function rebuild_current_free_slots(): void {
        $row = db()->query("SELECT id FROM academic_terms WHERE is_current = 1 LIMIT 1")->fetch_assoc();
        if (!$row) {
            return;
        }
        $termId = (int)$row['id'];
        $stmt = db()->prepare("CALL sp_rebuild_free_slots(?)");
        $stmt->bind_param("i", $termId);
        $stmt->execute();
        $stmt->close();
    }
?>
