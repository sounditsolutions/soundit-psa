# Custom tags, PR2 mockups (paper only)

These are mockups for the staff UI over the PR1 tags schema: a global vocabulary, and per-entity tags on
Person, Client and Asset. Each HTML file shows one state, and its PNG sits beside it. `_tags.css` is the
shared shell. All data is fake.

| File | Screen and state |
|---|---|
| `person-pills` | Person page: tag pills under the title, including one retired tag |
| `person-picker-search` | Person page: picker open with a search (Tech), plus Create |
| `client-picker-create` | Client page: Create a new tag from the picker (Admin; Tech sees the same) |
| `asset-picker-existing` | Asset page: a case-insensitive match offers the existing tag, with no Create |
| `people-index-filter-menu` | People index: the Tags filter menu open (`?tag[]=`, AND) |
| `people-index-filter-active` | People index: two active filter chips |
| `people-index-filter-empty` | People index: a filter with no result |
| `tag-page` | `/tags/{tag}`: records grouped by People, Clients and Assets |
| `settings-tags-admin` | Settings > Tags, Admin view: counts, Rename, Retire/Reactivate, Delete |
| `settings-tags-tech` | Settings > Tags, Tech view: Create kept, no admin controls rendered |
| `settings-tags-rename` | Settings > Tags: inline rename, case-insensitive collision refused |
| `settings-tags-delete-confirm` | Delete confirmation that names the affected record count per type |

The Clients and Assets indexes each have their own filter form today (`clients/index`, `assets/_list`);
only People uses a shared partial (`people/_list`). The mockups show People only. The build would add
one shared tag-filter partial and include it in all three forms.
