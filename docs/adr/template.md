# ADR-NNNN: <short decision title>

- Status: Proposed
- Template version: 1
- Date: YYYY-MM-DD
- Proposal owner: Operator review pending
- Supersedes: None
- Superseded by: None

## Context

Describe the product, safety, operational, or repository problem that makes the decision necessary. State the relevant constraints and the evidence that led to the proposal. Do not describe a proposed decision as accepted.

## Decision

State the proposed architectural decision precisely. Name the owning component, the data or control boundary, and the behavior that later implementation must preserve. A decision is not effective until an operator reviews and approves it.

## Alternatives

### Alternative considered

Explain the alternative, including why it was not selected. Cover material trade-offs rather than listing names only.

## Consequences

List the positive and negative consequences of adopting the decision. Include operational, data-model, deployment, and maintenance effects.

## Security implications

Describe authentication, authorization, target validation, secret handling, auditability, network exposure, and safety consequences. State which failures must block a mutation.

## Testing implications

Describe the offline tests, replay fixtures, contract tests, and any separately authorized hardware-in-the-loop validation needed to support the decision. Ordinary CI must not contact miners, private infrastructure, or production services.

## Dependencies

List the binding documents, completed or waived roadmap items, and other ADRs that this decision relies on. Use repository-relative Markdown links for local documents.

## Dependent work

Identify every numbered later issue whose body makes this decision a dependency or implementation boundary. Link each issue and briefly justify the mapping. If no numbered later issue is established, say so explicitly and name the dependent roadmap phase instead of inventing an issue number.

## Supersession rules

Explain how this decision can be changed or replaced. A later ADR must name the superseded ADR, preserve historical records, and receive operator approval before its status changes to Accepted.
