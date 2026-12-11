# Leyte Tourism Guide
## Git Branching and SCRUM Workflow

### 1. Project Overview

This repository contains the development files for the Leyte Tourism Guide Web-Based System with Interactive Maps and Real-Time Weather Information.

The project uses Git and GitHub to organize development work according to Jira SCRUM tasks.

### 2. Branching Strategy

Each SCRUM task must have its own branch.

The `main` branch serves as the central branch where completed SCRUM tasks are merged.

**Branch naming format:**

`SCRUM-{number}-{task-name}`

Examples:
- `SCRUM-5-User-Registration`
- `SCRUM-6-User-Login`
- `SCRUM-7-User-Logout`
- `SCRUM-8-Manage-User-Profile`
- `SCRUM-9-Save-User-Preferences`

### 3. Cumulative Branch Workflow

Each new SCRUM branch must be created from the latest updated `main` branch.

This ensures that the files from previous SCRUM tasks are already included in the next branch.

Example:

| Branch | Files included |
|---|---|
| SCRUM-5 | SCRUM-5 files |
| SCRUM-6 | SCRUM-5 and SCRUM-6 files |
| SCRUM-7 | SCRUM-5, SCRUM-6, and SCRUM-7 files |
| SCRUM-8 | SCRUM-5 through SCRUM-8 files |
| SCRUM-9 | SCRUM-5 through SCRUM-9 files |

Previous files must not be uploaded or committed again. Only new files assigned to the current SCRUM should be added.

### 4. Pull Request Configuration

Every SCRUM branch must be merged into `main` through a Pull Request.

Use the following settings:

- **Base:** `main`
- **Compare:** The current SCRUM branch

Example:

| Pull Request | Base | Compare |
|---|---|---|
| SCRUM-5 | `main` | `SCRUM-5-User-Registration` |
| SCRUM-6 | `main` | `SCRUM-6-User-Login` |
| SCRUM-7 | `main` | `SCRUM-7-User-Logout` |
| SCRUM-8 | `main` | `SCRUM-8-Manage-User-Profile` |
| SCRUM-9 | `main` | `SCRUM-9-Save-User-Preferences` |

GitHub should show only the new changes introduced by the current SCRUM, because previous SCRUM changes are already included in `main`.

### 5. Standard Workflow for Every SCRUM

Follow these steps for each SCRUM task:

1. Switch to the latest `main` branch.
2. Pull the latest changes from GitHub.
3. Create a new branch for the current SCRUM.
4. Add only the unique files assigned to that SCRUM.
5. Commit the changes.
6. Push the branch to GitHub.
7. Create a Pull Request.
8. Set Base to `main` and Compare to the current SCRUM branch.
9. Review the changed files.
10. Merge the Pull Request into `main`.
11. Repeat the process for the next SCRUM.

### 6. Important Rules

- Each SCRUM task must have its own branch.
- Always create a new SCRUM branch from the latest `main`.
- Do not create the next SCRUM branch before merging the previous SCRUM.
- Do not add the same existing files again in later SCRUM tasks.
- Previous SCRUM files must remain visible in subsequent branches.
- Every completed SCRUM branch must be merged into `main`.
- Check the Pull Request's changed files before merging.
- Do not merge unrelated or unfinished changes.

### 7. SCRUM Development Order

The development branches follow the Jira task sequence:

1. SCRUM-5: User Registration
2. SCRUM-6: User Login
3. SCRUM-7: User Logout
4. SCRUM-8: Manage User Profile
5. SCRUM-9: Save User Preferences
6. SCRUM-12: Browse Tourist Destination Directory
7. SCRUM-13: Filter Destinations by Category
8. SCRUM-14: View Detailed Destination Profiles
9. SCRUM-15: Personalized Preference Suggestion
10. SCRUM-16: Point-to-Point Route Planning
11. SCRUM-17: Destination Weather Advisory
12. SCRUM-18: Automatic One-Day Trip Planner
13. SCRUM-19: Submit Destination Ratings and Reviews
14. SCRUM-20: Save Preferred Tourist Destinations to Favorites
15. SCRUM-21: Track User Viewing and Travel History Logs
16. SCRUM-22: Manage Local Tourism Data CRUD Operations
17. SCRUM-26: Home Dashboard

### 8. Expected Result

By following this workflow, the `main` branch will gradually contain the completed project.

Each subsequent SCRUM branch will include all previously merged files while introducing only its own new changes.

**Development flow:**

`SCRUM-5 → main → SCRUM-6 → main → SCRUM-7 → main → ... → SCRUM-26 → main`

