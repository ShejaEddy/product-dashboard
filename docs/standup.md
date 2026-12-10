# Dev Standup

## Rechecking a saved question

The active meeting checks each pending ticket question against its saved YouTrack version. A source change retires an unworked question. If the updated ticket still needs a developer, it can appear as a fresh suggestion. Selecting it again uses the current owner and question. Recorded decisions, blockers and scheduled checks continue while the ticket is developer-owned. Standalone team topics keep their own meeting history.

| Ticket history | Active developer meeting |
| --- | --- |
| The saved question concerned a review. The assignee has since picked up the ticket. | Drop the old question from the cards, next meeting and copied agenda. |
| After verification, the reporter gives expected and actual quantities that differ. | Suggest checking that example with the assigned developer. Selecting it adds it to the meeting. |
| A developer has an outstanding decision and a scheduled check. | Keep the follow-up and show subsequent replies with the decision. |

Deploy the PHP changes together and reload Dev Standup. Rollback restores the previous PHP and regenerates the agenda. Both versions use the existing meeting tables.
