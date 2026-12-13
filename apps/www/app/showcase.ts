export const showcase = [
  {
    title: 'Scope a role to a team',
    description:
      'Give Dana permission to write to repositories as a team member. Check access with the organisation and team active so grants can come from either context.',
    action: {
      label: 'Use roles and contexts',
      to: '/php/guides/roles-and-contexts'
    },
    demo: {
      type: 'code',
      files: [
        {
          name: 'PHP',
          language: 'php',
          code: `<?php

use KirchDev\\Pbac\\Facades\\Pbac;

$roles = config('pbac.models.role');
$member = $roles::findOrCreate('member', $team);
$member->givePermissionTo('repositories.write');
$dana->assignRole($member, context: $team);

$allowed = Pbac::inContext(
    [$organisation, $team],
    fn () => $dana->can('repositories.write'),
);`
        },
        {
          name: 'Go',
          language: 'go',
          code: `place := pbac.In(team)
role, err := pbac.FindOrCreateRoleIn(ctx, place, "member")
if err != nil {
    return false, err
}
const ability = "repositories.write"
if err := role.GivePermissionTo(ctx, ability); err != nil {
    return false, err
}
err = pbac.AssignRoleIn(ctx, place, dana, role)
if err != nil {
    return false, err
}

scope, err := pbac.WithContexts(ctx, organisation, team)
if err != nil {
    return false, err
}
return pbac.Allows(scope, dana, ability)`
        },
        {
          name: 'Rust',
          language: 'rust',
          code: `use laravel_pbac::{ActiveContext, HasRoles, Place, Role};
use laravel_pbac::with_contexts;

let place = Place::of(&team);
let role = Role::find_or_create("member", place.clone())
    .await?;
let ability = "repositories.write";
role.give_permission_to(ability, None).await?;
dana.assign_role(&role, place).await?;

let contexts = [
    ActiveContext::of(&organisation),
    ActiveContext::of(&team),
];
let check = pbac.allows(&dana, ability, None);
let allowed = with_contexts(contexts, check).await?;`
        }
      ]
    }
  },
  {
    title: 'Override a grant with a denial',
    description:
      'During a maintenance window, freeze writes for a team. The stored policy selects the permission and context. Its denial takes precedence over role grants.',
    action: {
      label: 'Deny access with a policy',
      to: '/php/guides/deny-or-allow-with-policies'
    },
    demo: {
      type: 'code',
      files: [
        {
          name: 'PHP',
          language: 'php',
          code: `<?php

use Illuminate\\Database\\Eloquent\\Model;
use KirchDev\\Pbac\\Contracts\\AccessPolicy;
use KirchDev\\Pbac\\Facades\\Pbac;

final class FreezeWrites implements AccessPolicy
{
    public function decide(
        mixed $user,
        string $permission,
        array $contexts,
        ?Model $record,
        array $arguments,
    ): ?bool {
        return false;
    }
}

config(['pbac.policies.freeze' => FreezeWrites::class]);
Pbac::policies()->save(
    'freeze',
    appliesTo: 'all',
    permissions: ['repositories.write'],
    context: $team,
);`
        },
        {
          name: 'Go',
          language: 'go',
          code: `// Pass configurePolicies to pbac.New at startup.
func configurePolicies(cfg *pbac.Config) {
    cfg.Policies = map[string]pbac.AccessPolicy{
        "freeze": func(
            context.Context, any, string, []pbac.Target, any,
        ) (pbac.PolicyResult, error) {
            return pbac.PolicyDeny, nil
        },
    }
}

// Save the entry after the application starts.
return pbac.CreatePolicyEntry(ctx, pbac.PolicySettings{
    Name:        "freeze",
    Audience:    pbac.PolicyAll,
    Permissions: []string{"repositories.write"},
    Context:     team,
})`
        },
        {
          name: 'Rust',
          language: 'rust',
          code: `use laravel_pbac::{AccessPolicy, Context, PolicySettings};

// Register the rule in the application configuration.
config.policies.insert(
    "freeze".to_owned(),
    AccessPolicy::new(|_| Ok(Some(false))),
);

// Save the entry after the application starts.
let settings = PolicySettings {
    name: "freeze",
    applies_to: "all",
    all_permissions: false,
    permissions: &["repositories.write"],
    context: Some(Context::of(&team)),
};
pbac.policies().save(settings, None).await?;`
        }
      ]
    }
  },
  {
    title: 'Explain an access decision',
    description:
      'Read the decision reason and its trace to find the stored policy that denied access or the role that granted it. Trace values can be redacted in production.',
    action: {
      label: 'Read decision traces',
      to: '/php/guides/find-out-why-access-was-decided'
    },
    demo: {
      type: 'code',
      files: [
        {
          name: 'PHP',
          language: 'php',
          code: `<?php

use KirchDev\\Pbac\\Facades\\Pbac;

Pbac::inContext(
    $team,
    fn () => $dana->can('repositories.write'),
);

$decision = Pbac::lastDecision();
// pbac.policy_denied
echo $decision?->reason(), PHP_EOL;
echo $decision?->trace()->formatted();`
        },
        {
          name: 'Go',
          language: 'go',
          code: `scope, err := pbac.WithContexts(ctx, team)
if err != nil {
    return err
}
decision, err := pbac.Inspect(
    scope, dana, "repositories.write",
)
if err != nil {
    return err
}
if decision != nil {
    fmt.Println(decision.Reason()) // pbac.policy_denied
    fmt.Println(decision.Trace().Formatted())
}
return nil`
        },
        {
          name: 'Rust',
          language: 'rust',
          code: `use laravel_pbac::with_contexts;

let check = pbac.inspect(&dana, "repositories.write", None);
if let Some(decision) = with_contexts([&team], check).await? {
    println!("{}", decision.reason()); // pbac.policy_denied
    println!("{}", decision.trace().formatted());
}`
        }
      ]
    }
  }
] satisfies DuxtShowcase[];
