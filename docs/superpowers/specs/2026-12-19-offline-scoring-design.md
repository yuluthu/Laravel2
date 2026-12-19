# Offline scoring

Agreed 2026-12-19. A match can be run from start to finish on a pitch with bad signal: the
timekeeper's device keeps scoring, and what it recorded counts when it reconnects.

## Approaches

- **Keep both (chosen):** everyone's goals count. The device wins on the clock, and on any event both
  sides changed. The timekeeper is shown what others added, and the event's admins are told.
- **Device replaces all:** nothing counts twice, but another scorer's real goals disappear.

## On the device

- Every press shows at once and joins one queue: the clock, goals, cards, timeouts, flag catches, edits,
  releases and removals. The queue is sent in order, and again every two seconds until it arrives.
- The queue is saved in the browser per user and game, so it survives a refresh or a closed tab.
- Until the queue is sent, the device works out the target score and the end of the game itself.
- Changes the server refuses are kept and listed, with "Try again" and "Discard".
- Not covered: opening or refreshing the page still needs signal.

## On the server

- The device gives each event its id (`client_id`), so a repeat is recognised and later edits find it.
- Each change says how long ago it was made (`ago`, not a time, so a wrong device clock does no harm).
- A change made offline also carries `seen`: the last row of `game_changes` that device knew about. With
  it, the server skips the rules that depend on what happened meanwhile (game finished, flag already
  caught, no timeouts left, event removed). A device's flag catch replaces another: there is only one.
- The two-hour limit goes by when the change was made. A dishonest timekeeper could fake that time;
  accepted, because the game is flagged.
- Always checked: that the person runs this game.

## Flags and notifications

A game is flagged, with the reason, when changes made offline
1. arrive after someone else changed the game,
2. arrive after the two-hour limit, or
3. are refused because that person no longer runs the game (only for someone who did run it).

A short drop in signal with nothing to check flags nothing. Each new reason sends an in-app notification
to the event's admins (event admins for that event or all events; site admins if there are none). The
flag stays on the event page and game page until an admin marks it as checked, which also clears that
game's notifications for everyone.

No email or phone push.
