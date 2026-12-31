# Project Overview

This is a project focused on giving users lesser known indie game recommendations. Users authenticate via steam, so we can pull their library and compare their preferences against the indie games. It's still a WIP, but its core technologies are PostgreSQL for user data, and eventually vector database for recommendation. Core stack is PHP 8.5 + Laravel 13 (migrated from Kotlin/Spring on 2026-09-15).

## Project Rules

### Rule #1: Always use TDD
Whenever working on a new feature or bugfix, always implement the tests first which will initially fail and only be fixed once the implementation is done.

### Rule #2: Prefer Integration tests over Unit tests
Whenever writing a test, prefer integration tests that actually execute dependent code. If you're fixing func1, and func1 calls func2 which creates entities and fire messages, assert that the related entities/messages/whatever that should execute related to the fix was actually executed.

### Rule #3: 1-sentence class and method descriptions
Write a 1-sentence description on top of all classes and methods: Write a succinct but thorough summary of what a class or a method does right above its definition.

### Rule #4: Document non-trivial hacks
Document all non-trivial hacks or monkey-patches directly in code if scattered among multiple files. Always reference the other related files.

### Rule #5: Documentation
Write a public API documentation into docs/api_documentation.md, make it production-ready so that it can be directly shared with customers; don’t include internal information there. Write a high-level internal documentation about the implementation into docs/internal_documentation.md. Never write any local memories. You must include the memories in one of these documentation markdown files instead. If needed, create additional files in the docs/#{topic}.md directory and add them to git. These are just some examples. As of the time this is being written, no public api exists yet.

### Rule #6: Simplicity
Keep things simple. Don't overcomplicate the code. Write simple, human-readable, concise code. Whenever getting to a solution, think: "could this be solved in a simpler way?". Only scenarios where the complexity is required are allowed to actually be complex. Always use ponytail skill on the ultra level. We need to keep things human readable. An example of how reducing lines of code can make reading and understanding harder:

Don't:
```
$val = array_map(($array_filter($arr1)), $arr2);
```

Do:
```
$val = '';
for(i = 0..X) {
  $val = array_filter(...);
}
```

This example shows that you should prefer classic for loops than nesting method calls inside method calls. This is just one example of how to increase readability.

### Rule #7: E2E Feature testing
Whenever finishing implementing a feature, test it E2E either with a browser (if applicable) or via API request. Don't just test the happy path, test unhappy paths and one or two edge case (if applicable).

### Rule #8: Gracefully Fail
We should always prevent random 500's. A good error handling module should catch all errors, and always account for them.

### Rule #9: The "what if this breaks" rule
When implementing, always assume the worst. If you're writing a method that fires a message and adds to the DB, think: "what if the system dies during after sending the message, and the data was not commited?". This is a possible scenario for CDC, so always think of worst case scenarios, point them out, and propose solutions if required.

### Rule #10: Keeping this file updated
Whenever I tell you that you did something wrong, I might explicitly tell you to update this file. If so, you will update the Notes section. 

### Rule #11: Avoid using hard coded values in classes
When creating a constant variable, think if it should be in the config section. For example, if the variable is a steam URL that likely won't change soon, it's best to be at the config section (an env var). But if it's a constant number, then it's fine to be inside a class.

Don't:
```
class SteamOpenId
{
    private const LOGIN_URL = 'https://steamcommunity.com/openid/login';

    /** Only a claimed_id anchored at Steam's own identity namespace is acceptable. */
    private const CLAIMED_ID_PATTERN = '#^https://steamcommunity\.com/openid/id/(\d+)$#';
...
}
```

Do:
```
class SteamOpenId
{
    /** Receives the Steam OpenID endpoint from config, injected by the container. */
    public function __construct(
        #[Config('services.steam.login_url')] private readonly string $loginUrl,
    ) {}

    public function loginUrl(string $returnTo): string
    {
        return $this->loginUrl.'?'.http_build_query([...]);
    }
...
}
```

### Rule #12: Commit rules
Follow conventional commits rules when commiting. Always try to group the changes in relevant groups, rather than making one big commit.

Don't:
SteamClient.php,SteamGame.php,internal_documentation.md,CLAUDE.md,.env.exmaple -> Updating things

Do:
services.php,.env.example -> feat: make Steam endpoints configurable
SteamClient.php,SteamOpenId.php,SteamGame.php,SteamOpenIdTest.php -> refactor: inject Steam URLs via #[Config]
internal_documentation.md -> docs: document Steam endpoint config
...

Use Conventional Commits types: feat, fix, refactor, docs, test, chore, build.

### Rule #13: Logging
Logging is extremely important. Whenever going through a path, we need to know what's going on. Whenever something breaks or is not working, we should be able to easily check the logs for errors and function calls and then trace the issue. But we also shouldn't spam our logs with useless or excessive information.

Don't:
```
public function sum(): int
{
    Log::info('Initializing variables');
    $a = 1;
    $b = 2;
    Log::info('Adding them');
    $c = $a + $b;

    Log::info("Returning $c");
    return $c;
}
```

Do:
```
public function verifySteamLogin(array $params): ?string
{
    $claimedId = $params['openid.claimed_id'] ?? '';
    Log::info("User $claimedId returned from Steam login");

    if (! preg_match(self::CLAIMED_ID_PATTERN, $claimedId, $matches)) {
        Log::warning('Claimed ID does not match expected pattern', ['id' => $claimedId]);
        return null;
    }

    if (! $this->steamConfirmsSignature($params)) {
        Log::warning('Steam failed to confirm the signature', ['params' => $params, 'id' => $claimedId]);
        return null;
    }

    return $matches[1];
}
```

So whenever a path might fail and we're not throwing anything, we need to log it. In the example above, `verifySteamLogin` is called by the callback method. When it returns null, the callback must not log again: we already know why it failed, and a second log for the same issue is just noise. Avoid chained logs for the same issue.

Following the same idea, if nothing was logged as an error for a user, it means the operation succeeded. A lack of logs is also information.

We still need to know that the operation started, which is why the example logs the user returning from Steam. In short: log that something started, and log why it failed.

### Rule #14: Naming
Method names should be explicit and clearly explain what the method does, without being too long. For example, inside the class `SteamOpenId`, a method called `verify` should be named `verifyLoginDataIsValid`. The same goes for variables: inside that method, the variable `claimedId` is fine, because it clearly says what it holds.

## Routing Table
## Notes
- Stack: PHP 8.5 + Laravel 13 + PHPUnit 12. Run the suite with `php artisan test`; it fakes every
  Steam call and uses in-memory SQLite, so it needs neither Docker nor an API key.
- Postgres runs via `docker compose up -d` on localhost:5432. Only the running app needs it.
- Migrated from Kotlin/Spring on 2026-09-15. The Spring Modulith rule was dropped with it: module
  boundaries are convention now, not enforced by a test. See docs/internal_documentation.md.
- Never write the Steam API key anywhere but `.env`.
- Never add comments explaining a log line. Comments are only for the 1-sentence class and method
  descriptions (Rule #3) and for non-trivial hacks (Rule #4).
