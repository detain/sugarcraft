# VHS tape — CandyMinesweeper flagging.
# `f` is not a toggle: it walks the marker cycle plain → flag → `?` → plain
# (Cell::cycleMarker), so this demo presses it all the way round one cell and
# leaves the last two cells standing mid-cycle — a flag and a `?` on screen.
# Render with: `vhs .vhs/flagging.tape` (from the candy-minesweeper/ lib dir, as CI does)
Output .vhs/flagging.gif

Set FontSize 14
Set Width 600
Set Height 400
Set TypingSpeed 0ms
Set Theme "TokyoNight"

Type "./bin/candy-minesweeper"
Enter
Sleep 1s

Down  Sleep 200ms
Down  Sleep 200ms
Right Sleep 200ms

# One cell, three presses: the full cycle in order.
Type "f"  Sleep 300ms  # press 1: plain → flag
Type "f"  Sleep 300ms  # press 2: flag → question (a flag is never removed by one press)
Type "f"  Sleep 300ms  # press 3: question → plain, the round trip closes

# Two more cells, stopped mid-cycle, so both markers show on the last frame.
Right Sleep 200ms
Type "f"  Sleep 300ms  # plain → flag
Right Sleep 200ms
Type "f"  Sleep 300ms  # plain → flag
Type "f"  Sleep 300ms  # flag → question
Sleep 500ms

Type "q"
